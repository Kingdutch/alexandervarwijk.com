<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\av_mcp\Image\ImageCleaner;
use Drupal\av_mcp\RemoteImageFetcher;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\File\FileExists;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\file\Upload\InputStreamUploadedFile;
use Drupal\image\Entity\ImageStyle;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media_library\Form\FileUploadForm;
use Drupal\media_library\MediaLibraryState;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that images end up upright and without metadata.
 *
 * The test image is wider than it's high, with a different colour in each
 * corner. "SECRET" stands for the metadata in it.
 */
#[Group('av_mcp')]
#[RunTestsInSeparateProcesses]
final class ImageCleaningTest extends McpKernelTestBase {

  /**
   * The corner colours: top left, top right, bottom left, bottom right.
   */
  private const CORNERS = [[255, 0, 0], [0, 255, 0], [0, 0, 255], [255, 255, 255]];

  /**
   * The responses the mocked HTTP client gives to media_upload.
   */
  private MockHandler $responses;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['link', 'media', 'media_library'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition(RemoteImageFetcher::class)->setClass(TestRemoteImageFetcher::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', 'file_usage');
    $this->installConfig(['av_mcp', 'image', 'media', 'media_library', 'system']);

    $sync = new FileStorage(dirname($this->root) . '/config/sync');
    MediaType::create($sync->read('media.type.image'))->save();
    foreach (['image', 'credit', 'source'] as $name) {
      FieldStorageConfig::create($sync->read("field.storage.media.field_media_$name"))->save();
      FieldConfig::create($sync->read("field.field.media.image.field_media_$name"))->save();
    }
    $this->container->get('entity_display.repository')->getFormDisplay('media', 'image')
      ->setComponent('field_media_image', ['type' => 'image_image'])
      ->save();
    foreach ($sync->listAll('simple_oauth.oauth2_scope.mcp_media') as $name) {
      Oauth2Scope::create($sync->read($name))->save();
    }

    TestRemoteImageFetcher::$addresses = ['images.unsplash.com' => ['151.101.2.208']];
    $this->responses = new MockHandler();
    $this->container->set('http_client', new Client(['handler' => HandlerStack::create($this->responses)]));

    $this->author = $this->createUser([
      'access content',
      'access mcp server',
      'create image media',
      'view media',
    ]);
    $this->setCurrentToken(['mcp', 'mcp:media']);
  }

  /**
   * The upload paths.
   */
  public static function uploads(): array {
    return ['media form' => ['mediaForm'], 'media library' => ['mediaLibrary'], 'media_upload' => ['mediaUpload']];
  }

  /**
   * A photo is stored upright and clean, and so are its derivatives.
   */
  #[DataProvider('uploads')]
  public function testUpload(string $path): void {
    foreach (range(1, 8) as $orientation) {
      $data = $this->image('jpeg', $orientation);
      $file = $this->$path($data);

      $uri = $file->getFileUri();
      $this->assertUpright($uri, 120, 80);
      $this->assertClean($uri);
      $this->assertSame(filesize($uri), (int) $file->getSize());
      if ($orientation === 1) {
        $this->assertSamePixels($data, file_get_contents($uri));
      }
      foreach (ImageStyle::loadMultiple() as $style) {
        $derivative = $style->buildUri($uri);
        $this->assertTrue($style->createDerivative($uri, $derivative));
        $this->assertUpright($derivative);
      }
    }
  }

  /**
   * A sideways photo above the maximum resolution is turned, then resized.
   */
  #[DataProvider('uploads')]
  public function testMaximumResolution(string $path): void {
    $uri = $this->$path($this->image('jpeg', 6, 3000, 2000))->getFileUri();
    $this->assertUpright($uri, 2560, 1707);
    $this->assertClean($uri);
  }

  /**
   * The file types, with and without a rotation.
   */
  public static function types(): iterable {
    foreach (['jpeg', 'png', 'gif', 'webp', 'webp lossless'] as $type) {
      yield $type => [$type, 1];
      // GIFs can't hold EXIF data.
      if ($type !== 'gif') {
        yield "$type, sideways" => [$type, 6];
      }
    }
  }

  /**
   * Each file type loses its metadata, but not its colour profile.
   */
  #[DataProvider('types')]
  public function testTypes(string $type, int $orientation): void {
    $data = $this->image($type, $orientation);
    $this->assertStringContainsString('SECRET', $data);
    $uri = 'public://image';
    file_put_contents($uri, $data);
    $cleaner = $this->container->get(ImageCleaner::class);

    $this->assertNotNull($cleaner->clean($uri));
    $this->assertUpright($uri, 120, 80);
    $this->assertClean($uri, $type !== 'gif');
    if ($orientation === 1) {
      $this->assertSamePixels($data, file_get_contents($uri));
    }
    $this->assertNull($cleaner->clean($uri), 'A clean image is left alone.');
  }

  /**
   * Images that can't be read are left as they are.
   */
  public function testBrokenImages(): void {
    $cleaner = $this->container->get(ImageCleaner::class);
    foreach (['jpeg', 'png', 'gif', 'webp'] as $type) {
      $data = substr($this->image($type, 1), 0, -20);
      file_put_contents('public://broken', $data);
      $this->assertNull($cleaner->clean('public://broken'), $type);
      $this->assertSame($data, file_get_contents('public://broken'));
    }
  }

  /**
   * The update repairs the images on the site, once, and survives broken ones.
   */
  public function testPostUpdate(): void {
    $this->container->get('module_handler')->loadInclude('av_mcp', 'post_update.php');
    $sideways = $this->existingMedia('sideways.jpg', $this->image('jpeg', 6));
    $upright = $this->existingMedia('upright.jpg', $this->image('jpeg', 1));
    file_put_contents('public://loose.png', $this->image('png', 1));
    $broken = substr($this->image('jpeg', 6), 0, -20);
    file_put_contents('public://broken.jpg', $broken);
    $before = $sideways->toArray();
    $style = ImageStyle::load('wide');
    $old_derivative = $style->buildUri('public://sideways.jpg');
    $style->createDerivative('public://sideways.jpg', $old_derivative);

    $this->assertStringStartsWith('Cleaned 3 images, 1 of which were turned upright.', av_mcp_post_update_clean_images());

    $sideways = Media::load($sideways->id());
    $file = $this->imageFile($sideways);
    $uri = $file->getFileUri();
    $this->assertNotSame('public://sideways.jpg', $uri);
    $this->assertFileDoesNotExist('public://sideways.jpg');
    $this->assertFileDoesNotExist($old_derivative);
    $this->assertUpright($uri, 120, 80);
    $this->assertClean($uri);
    $this->assertSame(filesize($uri), (int) $file->getSize());
    // Only the dimensions change on the media item.
    $after = $sideways->toArray();
    foreach (['field_media_image', 'thumbnail'] as $field) {
      $this->assertSame([80, 120], [(int) $before[$field][0]['width'], (int) $before[$field][0]['height']]);
      $this->assertSame([120, 80], [(int) $after[$field][0]['width'], (int) $after[$field][0]['height']]);
      unset($before[$field][0]['width'], $before[$field][0]['height'], $after[$field][0]['width'], $after[$field][0]['height']);
    }
    unset($before['changed'], $after['changed']);
    $this->assertEquals($before, $after);

    $this->assertSame('public://upright.jpg', $this->imageFile($upright)->getFileUri());
    $this->assertClean('public://upright.jpg');
    $this->assertClean('public://loose.png');
    $this->assertSame($broken, file_get_contents('public://broken.jpg'));

    $hash = md5_file($uri);
    $this->assertStringStartsWith('Cleaned 0 images', av_mcp_post_update_clean_images());
    $this->assertSame($uri, File::load($file->id())->getFileUri());
    $this->assertSame($hash, md5_file($uri));
  }

  /**
   * Uploads through the media form, whose image widget sets the validators.
   */
  protected function mediaForm(string $data): FileInterface {
    $form = $this->container->get('entity.form_builder')->getForm(Media::create(['bundle' => 'image']), 'add');
    return $this->upload($data, $form['field_media_image']['widget'][0]['#upload_validators']);
  }

  /**
   * Uploads through the media library's upload form.
   */
  protected function mediaLibrary(string $data): FileInterface {
    $state = MediaLibraryState::create('media_library.opener.editor', ['image'], 'image', 1);
    $form_state = (new FormState())->set('media_library_state', $state);
    $form = $this->container->get('form_builder')->buildForm(FileUploadForm::class, $form_state);
    return $this->upload($data, $form['container']['upload']['#upload_validators']);
  }

  /**
   * Uploads with the media_upload tool.
   */
  protected function mediaUpload(string $data): FileInterface {
    $this->responses->append(new Response(200, ['Content-Type' => 'image/jpeg'], $data));
    $result = $this->executeTool('media_upload', [
      'url' => 'https://images.unsplash.com/photo',
      'name' => 'Photo',
      'alt' => 'Alt',
    ]);
    return $this->imageFile(Media::load($result['id']));
  }

  /**
   * Loads the file of an image media item.
   */
  private function imageFile(Media $media): FileInterface {
    return File::load($media->getSource()->getSourceFieldValue($media));
  }

  /**
   * Handles an uploaded file as a form does.
   */
  private function upload(string $data, array $validators): FileInterface {
    $path = $this->container->get('file_system')->tempnam('temporary://', 'upload');
    file_put_contents($path, $data);
    $uploaded = new InputStreamUploadedFile('photo.jpg', 'photo.jpg', $path, strlen($data));
    $result = $this->container->get('file.upload_handler')->handleFileUpload($uploaded, $validators, 'public://', FileExists::Rename);
    $this->assertCount(0, $result->getViolations());
    return $result->getFile();
  }

  /**
   * Creates a media item as it was stored before images were cleaned.
   */
  private function existingMedia(string $name, string $data): Media {
    file_put_contents("public://$name", $data);
    $file = File::create(['uri' => "public://$name", 'status' => 1]);
    $file->save();
    $media = Media::create([
      'bundle' => 'image',
      'name' => $name,
      'field_media_image' => ['target_id' => $file->id(), 'alt' => 'The alt text'],
    ]);
    $media->save();
    return Media::load($media->id());
  }

  /**
   * Asserts that each colour is in its corner, and the size if it's given.
   */
  private function assertUpright(string $uri, ?int $width = NULL, ?int $height = NULL): void {
    $image = imagecreatefromstring(file_get_contents($uri));
    $right = imagesx($image) - 1;
    $bottom = imagesy($image) - 1;
    if ($width) {
      $this->assertSame([$width, $height], [$right + 1, $bottom + 1]);
    }
    foreach ([[0, 0], [$right, 0], [0, $bottom], [$right, $bottom]] as $corner => [$x, $y]) {
      $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));
      foreach (['red', 'green', 'blue'] as $channel => $name) {
        $this->assertEqualsWithDelta(self::CORNERS[$corner][$channel], $color[$name], 40, "Corner $corner of $uri");
      }
    }
  }

  /**
   * Asserts that a file has no metadata, and does have its colour profile.
   */
  private function assertClean(string $uri, bool $profile = TRUE): void {
    $data = file_get_contents($uri);
    foreach (['SECRET', 'Exif', 'EXIF', 'eXIf', 'gd-jpeg'] as $metadata) {
      $this->assertStringNotContainsString($metadata, $data);
    }
    if ($profile) {
      $this->assertStringContainsString(str_starts_with($data, "\x89PNG") ? gzcompress($this->profile(), 0) : $this->profile(), $data);
    }
  }

  /**
   * Asserts that two files show exactly the same pixels.
   */
  private function assertSamePixels(string $expected, string $actual): void {
    $raw = function (string $data): string {
      ob_start();
      imagebmp(imagecreatefromstring($data));
      return ob_get_clean();
    };
    $this->assertSame(md5($raw($expected)), md5($raw($actual)));
  }

  /**
   * Returns an RGB colour profile: a valid header, and no tags.
   */
  private function profile(): string {
    $header = str_pad(pack('N', 132) . "test\4\0\0\0mntrRGB XYZ ", 36, "\0") . 'acsp';
    return str_pad(str_pad($header, 68, "\0") . "\0\0\xF6\xD6\0\1\0\0\0\0\xD3\x2D", 132, "\0");
  }

  /**
   * Makes an image with metadata, stored so that its orientation undoes it.
   */
  private function image(string $type, int $orientation, int $width = 120, int $height = 80): string {
    $image = imagecreatetruecolor($width, $height);
    foreach (self::CORNERS as $corner => $color) {
      $x = $corner % 2 * intdiv($width, 2);
      $y = intdiv($corner, 2) * intdiv($height, 2);
      imagefilledrectangle($image, $x, $y, $x + intdiv($width, 2), $y + intdiv($height, 2), imagecolorallocate($image, ...$color));
    }
    // The reverse of what the EXIF specification says each value means.
    if (in_array($orientation, [2, 4, 5, 7], TRUE)) {
      imageflip($image, IMG_FLIP_HORIZONTAL);
    }
    $image = imagerotate($image, [3 => 180, 4 => 180, 5 => 90, 6 => 90, 7 => 270, 8 => 270][$orientation] ?? 0, 0);

    [$function, $arguments] = match ($type) {
      'jpeg' => ['imagejpeg', [95]],
      'png' => ['imagepng', []],
      'gif' => ['imagegif', []],
      'webp' => ['imagewebp', [95]],
      'webp lossless' => ['imagewebp', [IMG_WEBP_LOSSLESS]],
    };
    ob_start();
    $function($image, NULL, ...$arguments);
    $data = ob_get_clean();

    // Two EXIF entries: a description and the orientation.
    $exif = "MM\0*" . pack('N', 8) . pack('n', 2)
      . pack('nnNN', 0x010E, 2, 7, 38) . pack('nnNnn', 0x0112, 3, 1, $orientation, 0)
      . pack('N', 0) . "SECRET\0";
    $profile = $this->profile();
    $segment = fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
    $png = fn (string $name, string $payload): string => pack('N', strlen($payload)) . $name . $payload . pack('N', crc32($name . $payload));
    $riff = fn (string $name, string $payload): string => $name . pack('V', strlen($payload)) . $payload . (strlen($payload) % 2 ? "\0" : '');
    switch ($type) {
      case 'jpeg':
        return substr($data, 0, 2)
          . $segment(0xE1, "Exif\0\0$exif")
          . $segment(0xE1, "http://ns.adobe.com/xap/1.0/\0SECRET")
          . $segment(0xE2, "ICC_PROFILE\0\1\1$profile")
          . $segment(0xE2, "MPF\0SECRET")
          . $segment(0xED, "Photoshop 3.0\0SECRET")
          . $segment(0xFE, 'SECRET')
          . substr($data, 2)
          // Phones add more pictures, with metadata of their own.
          . "\xFF\xD8SECRET\xFF\xD9";

      case 'png':
        return substr($data, 0, 33)
          . $png('iCCP', "name\0\0" . gzcompress($profile, 0))
          . $png('eXIf', $exif)
          . $png('tEXt', "Comment\0SECRET")
          . $png('iTXt', "XML:com.adobe.xmp\0\0\0\0\0SECRET")
          . substr($data, 33) . 'SECRET';

      case 'gif':
        return substr($data, 0, -1) . "!\xFE\6SECRET\0!\xFF\x0BXMP DataXMP\6SECRET\0;SECRET";

      default:
        $header = "\x2C\0\0\0" . substr(pack('V', imagesx($image) - 1), 0, 3) . substr(pack('V', imagesy($image) - 1), 0, 3);
        $chunks = $riff('VP8X', $header) . $riff('ICCP', $profile) . substr($data, 12)
          . $riff('EXIF', $exif) . $riff('XMP ', 'SECRET!');
        return 'RIFF' . pack('V', strlen($chunks) + 4) . 'WEBP' . $chunks;
    }
  }

}
