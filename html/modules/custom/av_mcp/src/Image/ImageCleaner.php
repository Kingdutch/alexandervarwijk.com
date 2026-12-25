<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Image;

use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns image files upright and removes their metadata.
 *
 * Cameras store a photo as the sensor saw it, with an EXIF tag that says how
 * to turn it. GD ignores the tag and drops it, so image styles and resized
 * originals would lie on their side.
 */
final class ImageCleaner {

  /**
   * The image types that are cleaned.
   */
  private const TYPES = [
    IMAGETYPE_JPEG,
    IMAGETYPE_PNG,
    IMAGETYPE_GIF,
    IMAGETYPE_WEBP,
  ];

  /**
   * How to undo each EXIF orientation.
   *
   * The angle is counter-clockwise, as GD has it; the image is mirrored
   * after it's turned.
   */
  private const TURNS = [
    2 => [0, TRUE],
    3 => [180, FALSE],
    4 => [180, TRUE],
    5 => [270, TRUE],
    6 => [270, FALSE],
    7 => [90, TRUE],
    8 => [90, FALSE],
  ];

  /**
   * The quality of a turned JPEG or WebP, high because it's an original.
   */
  private const QUALITY = 90;

  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    #[Autowire(service: 'logger.channel.image')]
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Reads a file, or returns NULL if it isn't an image that can be cleaned.
   */
  public function read(string $uri): ?ImageData {
    $type = @getimagesize($uri)[2] ?? NULL;
    if (!in_array($type, self::TYPES, TRUE)) {
      return NULL;
    }
    try {
      return new ImageData((string) file_get_contents($uri), $type);
    }
    catch (\UnexpectedValueException $e) {
      $this->logger->error('Could not remove the metadata of @uri: @message', [
        '@uri' => $uri,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Turns an image upright and removes its metadata, keeping its profile.
   *
   * The pixels are only written anew when the image must be turned. A file
   * that can't be read or written safely is left as it is, and logged.
   *
   * @param string $uri
   *   The file's URI or path.
   * @param string $profile
   *   (optional) The colour profile the image had before GD resized it.
   *
   * @return \Drupal\av_mcp\Image\ImageData|null
   *   The image as it was, or NULL if the file wasn't changed.
   */
  public function clean(string $uri, string $profile = ''): ?ImageData {
    $original = $image = $this->read($uri);
    if (!$original) {
      return NULL;
    }
    $temporary = NULL;
    try {
      [$width, $height] = getimagesizefromstring($original->data);
      if ($image->orientation > 1) {
        if ($image->orientation >= 5) {
          [$width, $height] = [$height, $width];
        }
        $profile = $image->rgbProfile();
        $image = $this->turn($image);
      }
      $image->addProfile($profile);
      $data = $image->toString();
      if ($data === $original->data) {
        return NULL;
      }

      // Replace the file only once the new one is complete.
      $temporary = $this->fileSystem->tempnam($this->fileSystem->dirname($uri), 'image');
      if (!$temporary || file_put_contents($temporary, $data) !== strlen($data)) {
        throw new \RuntimeException('the new file could not be written.');
      }
      if (array_slice(getimagesize($temporary) ?: [], 0, 3) !== [$width, $height, $original->type]) {
        throw new \RuntimeException('the new file is not the same image.');
      }
      $permissions = fileperms($uri) & 0777;
      $this->fileSystem->move($temporary, $uri, FileExists::Replace);
      $this->fileSystem->chmod($uri, $permissions);
      return $original;
    }
    catch (\Throwable $e) {
      if ($temporary && file_exists($temporary)) {
        unlink($temporary);
      }
      $this->logger->error('Could not clean the image @uri: @message', ['@uri' => $uri, '@message' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * Writes an image's pixels upright.
   */
  private function turn(ImageData $image): ImageData {
    $pixels = $image->isAnimated() ? FALSE : @imagecreatefromstring($image->data);
    if (!$pixels) {
      throw new \RuntimeException('its pixels could not be read.');
    }
    [$angle, $mirror] = self::TURNS[$image->orientation];
    if ($angle) {
      $pixels = imagerotate($pixels, $angle, 0);
    }
    if ($mirror) {
      imageflip($pixels, IMG_FLIP_HORIZONTAL);
    }
    imagealphablending($pixels, FALSE);
    imagesavealpha($pixels, TRUE);
    ob_start();
    try {
      // GIFs can't hold EXIF data, so they are never turned.
      $written = match ($image->type) {
        IMAGETYPE_JPEG => imagejpeg($pixels, NULL, self::QUALITY),
        IMAGETYPE_PNG => imagepng($pixels),
        IMAGETYPE_WEBP => imagewebp($pixels, NULL, self::QUALITY),
      };
    }
    finally {
      $data = (string) ob_get_clean();
    }
    if (!$written) {
      throw new \RuntimeException('the turned image could not be written.');
    }
    return new ImageData($data, $image->type);
  }

}
