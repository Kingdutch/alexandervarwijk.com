<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\av_mcp\RemoteImageFetcher;
use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileRepositoryInterface;
use Drupal\mcp_server\Attribute\Tool;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates an image media item from an image on an allow-listed host.
 *
 * It only ever creates a new item: no tool deletes, edits or replaces media.
 */
#[Tool(
  id: 'media_upload',
  label: new TranslatableMarkup('Upload image'),
  description: new TranslatableMarkup('Adds an image to the media library of alexandervarwijk.com from an https link that Alexander gave you, and returns the new media item as media_list does. Only links to the allow-listed hosts (by default images.unsplash.com) are accepted, within the size cap (by default 10 MB), as GIF, JPEG, PNG or WebP; a refusal names the allowed hosts or the cap. Image media have no credit field, so a credit is added to the name in parentheses. Use the returned id to set the image on a Canvas component.'),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'url' => [
        'type' => 'string',
        'description' => 'The https link to the image, for example "https://images.unsplash.com/photo-…".',
      ],
      'name' => [
        'type' => 'string',
        'description' => 'The name of the media item in the library.',
      ],
      'alt' => [
        'type' => 'string',
        'description' => 'The alt text: what the image shows, for people who can\'t see it.',
      ],
      'credit' => [
        'type' => 'string',
        'description' => 'Who made the image, for example "Photo by Jane Doe on Unsplash". Optional.',
      ],
    ],
    'required' => ['url', 'name', 'alt'],
  ],
  readOnly: FALSE,
  destructive: FALSE,
  idempotent: FALSE,
  openWorld: TRUE,
)]
final class MediaUpload extends MediaToolBase {

  /**
   * The media type uploads create.
   */
  private const BUNDLE = 'image';

  /**
   * Downloads the image.
   */
  private RemoteImageFetcher $fetcher;

  /**
   * Writes the image to a file entity.
   */
  private FileRepositoryInterface $fileRepository;

  /**
   * Prepares the upload directory.
   */
  private FileSystemInterface $fileSystem;

  /**
   * Turns the URL's file name into a safe one.
   */
  private TransliterationInterface $transliteration;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->fetcher = $container->get(RemoteImageFetcher::class);
    $instance->fileRepository = $container->get('file.repository');
    $instance->fileSystem = $container->get('file_system');
    $instance->transliteration = $container->get('transliteration');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function checkAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'create ' . self::BUNDLE . ' media');
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    foreach (['url', 'name', 'alt'] as $input) {
      if (trim((string) ($arguments[$input] ?? '')) === '') {
        throw new ToolCallException(sprintf('"%s" is required.', $input));
      }
    }
    if (!$this->entityTypeManager->getAccessControlHandler('media')->createAccess(self::BUNDLE, $this->currentUser)) {
      throw new ToolCallException('You may not add images to the media library.');
    }

    $image = $this->fetcher->fetch($arguments['url']);

    $name = trim($arguments['name']);
    $credit = trim((string) ($arguments['credit'] ?? ''));
    /** @var \Drupal\media\MediaInterface $media */
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => self::BUNDLE,
      'uid' => $this->currentUser->id(),
      'name' => $credit === '' ? $name : "$name ($credit)",
    ]);

    // Write the file where the image field keeps its uploads. Validating the
    // media checks the file against the field's settings too.
    $item = $media->get($media->getSource()->getConfiguration()['source_field'])->appendItem();
    $directory = $item->getUploadLocation();
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $file_name = $this->fileName($image['url']) . '.' . $image['extension'];
    $file = $this->fileRepository->writeData($image['data'], "$directory/$file_name", FileExists::Rename);
    $item->setValue(['target_id' => $file->id(), 'alt' => trim($arguments['alt'])]);
    $errors = [];
    foreach ($media->validate() as $violation) {
      $errors[] = sprintf('%s: %s', $violation->getPropertyPath() ?: 'media', strip_tags((string) $violation->getMessage()));
    }
    if ($errors) {
      $file->delete();
      throw new ToolCallException('The image was not added. ' . implode(' ', $errors));
    }

    $media->save();
    return $this->summarize($media);
  }

  /**
   * Makes a file name, without extension, from the last part of a URL's path.
   */
  private function fileName(string $url): string {
    $base = pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_FILENAME);
    $name = preg_replace('/[^a-z0-9_-]+/', '-', strtolower($this->transliteration->transliterate($base)));
    return trim($name, '-') ?: 'image';
  }

}
