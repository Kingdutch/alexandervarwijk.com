<?php

declare(strict_types=1);

namespace Drupal\av_mcp;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Component\Utility\Bytes;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\media\MediaInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

/**
 * Receives the PDF of a talk's slides at a single-use address.
 *
 * A PDF is too large for a tool argument, and an MCP client doesn't give its
 * OAuth token to the commands it runs. So media_upload_slides, which does
 * check the token, hands out an address with a random secret in it, and the
 * file is sent there. Only a hash of the secret is stored. The first request
 * to an address uses it up, whether or not the file is accepted.
 */
final class SlidesUpload {

  /**
   * The media type uploads create.
   */
  public const BUNDLE = 'slides_pdf';

  /**
   * How long an address works, in seconds.
   */
  public const LIFETIME = 600;

  /**
   * The field of the media type that holds the PDF.
   */
  private const FIELD = 'field_media_file';

  public function __construct(
    private readonly KeyValueExpirableFactoryInterface $keyValueFactory,
    #[Autowire(service: 'lock')]
    private readonly LockBackendInterface $lock,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly FileSystemInterface $fileSystem,
    #[Autowire(service: 'transliteration')]
    private readonly TransliterationInterface $transliteration,
  ) {}

  /**
   * Allows one upload, and returns the secret of its address.
   */
  public function allow(AccountInterface $account, string $name): string {
    $token = Crypt::randomBytesBase64();
    $this->store()->setWithExpire(hash('sha256', $token), [
      'uid' => $account->id(),
      'name' => $name,
    ], self::LIFETIME);
    return $token;
  }

  /**
   * The largest PDF the media type's file field takes, in bytes.
   *
   * The file is read from the request's body, so PHP's own upload limits
   * don't apply.
   */
  public function maxBytes(): int {
    $field = $this->entityTypeManager->getStorage('field_config')->load('media.' . self::BUNDLE . '.' . self::FIELD);
    return (int) Bytes::toNumber($field->getSetting('max_filesize'));
  }

  /**
   * Creates the media item from the file sent to an address.
   *
   * @param string $token
   *   The secret in the address.
   * @param resource $body
   *   The request's body.
   * @param int|null $length
   *   The request's Content-Length, if it has one.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpException
   *   When the address isn't valid, or the file isn't a PDF within the limit.
   */
  public function receive(string $token, $body, ?int $length): MediaInterface {
    $upload = $this->claim($token);
    $user = $upload ? $this->entityTypeManager->getStorage('user')->load($upload['uid']) : NULL;
    // The user may have been blocked or lost the permission since.
    if (!$user instanceof UserInterface || !$user->isActive() || !$this->entityTypeManager->getAccessControlHandler('media')->createAccess(self::BUNDLE, $user)) {
      throw new AccessDeniedHttpException('This upload address is unknown, expired or already used. Ask media_upload_slides for a new one.');
    }

    // PHP removes this file once nothing uses it, at the latest when the
    // request ends.
    $temporary = tmpfile();
    $this->read($body, $temporary, $length);
    $path = stream_get_meta_data($temporary)['uri'];
    $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
    if ($mime !== 'application/pdf') {
      throw new UnsupportedMediaTypeHttpException(sprintf('The file is not a PDF (its content is "%s").', $mime));
    }
    $this->accountSwitcher->switchTo($user);
    try {
      return $this->createMedia($path, $upload['name'], $user);
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * Takes an upload out of the store, so that only one request can use it.
   *
   * @return array{uid: int|string, name: string}|null
   *   The upload, or NULL if there is none for this secret.
   */
  private function claim(string $token): ?array {
    $key = hash('sha256', $token);
    if (!$this->lock->acquire("av_mcp_slides:$key")) {
      return NULL;
    }
    $upload = $this->store()->get($key);
    $this->store()->delete($key);
    $this->lock->release("av_mcp_slides:$key");
    return $upload;
  }

  /**
   * Copies the request's body to a file, up to the size limit.
   *
   * @param resource $body
   *   The request's body.
   * @param resource $file
   *   The file to write to.
   * @param int|null $length
   *   The request's Content-Length, if it has one.
   */
  private function read($body, $file, ?int $length): void {
    $max_bytes = $this->maxBytes();
    // One byte past the limit is enough to know that the file is too large.
    $size = $length > $max_bytes ? $length : stream_copy_to_stream($body, $file, $max_bytes + 1);
    if ($size > $max_bytes) {
      throw new HttpException(413, sprintf('The file is larger than %d MB.', $max_bytes / 1048576));
    }
    if ($size === FALSE || ($length !== NULL && $size !== $length)) {
      throw new BadRequestHttpException('The file did not arrive completely.');
    }
  }

  /**
   * Stores a PDF where the media type keeps its files, and creates the media.
   */
  private function createMedia(string $path, string $name, UserInterface $owner): MediaInterface {
    /** @var \Drupal\media\MediaInterface $media */
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => self::BUNDLE,
      'uid' => $owner->id(),
      'name' => $name,
    ]);
    /** @var \Drupal\file\Plugin\Field\FieldType\FileItem $item */
    $item = $media->get(self::FIELD)->appendItem();
    $directory = $item->getUploadLocation();
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $file_name = preg_replace('/[^a-z0-9_-]+/', '-', strtolower($this->transliteration->transliterate($name)));
    $file_name = trim(substr($file_name, 0, 100), '-') ?: 'slides';
    $uri = $this->fileSystem->copy($path, "$directory/$file_name.pdf", FileExists::Rename);

    /** @var \Drupal\file\FileInterface $file */
    $file = $this->entityTypeManager->getStorage('file')->create(['uri' => $uri, 'uid' => $owner->id()]);
    try {
      // The file is temporary until the media item that uses it is saved.
      $file->save();
      $item->setValue(['target_id' => $file->id()]);
      $errors = [];
      foreach ($media->validate() as $violation) {
        $errors[] = sprintf('%s: %s', $violation->getPropertyPath() ?: 'media', strip_tags((string) $violation->getMessage()));
      }
      if ($errors) {
        throw new UnprocessableEntityHttpException('The slides were not added. ' . implode(' ', $errors));
      }
      $media->save();
    }
    catch (\Throwable $e) {
      // Deleting the entity deletes its file too.
      $file->isNew() ? $this->fileSystem->delete($uri) : $file->delete();
      throw $e;
    }
    return $media;
  }

  /**
   * The uploads that are allowed, by the hash of their secret.
   */
  private function store(): KeyValueStoreExpirableInterface {
    return $this->keyValueFactory->get('av_mcp.slides_upload');
  }

}
