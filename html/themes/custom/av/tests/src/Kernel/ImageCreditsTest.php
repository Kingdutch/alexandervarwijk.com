<?php

declare(strict_types=1);

namespace Drupal\Tests\av\Kernel;

use Drupal\av\ImageCredits;
use Drupal\Core\Config\FileStorage;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\node\Traits\NodeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "Image credits" line at the end of a post.
 */
#[Group('av')]
#[RunTestsInSeparateProcesses]
final class ImageCreditsTest extends KernelTestBase {

  use ContentTypeCreationTrait;
  use NodeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'file',
    'filter',
    'image',
    'link',
    'media',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['filter', 'image', 'media', 'node', 'system']);

    // The image media type, its fields and the post's hero as in config/sync.
    $sync = new FileStorage(dirname($this->root) . '/config/sync');
    MediaType::create($sync->read('media.type.image'))->save();
    $this->createContentType(['type' => 'post']);
    foreach ([
      'media.field_media_image' => 'media.image.field_media_image',
      'media.field_media_credit' => 'media.image.field_media_credit',
      'media.field_media_source' => 'media.image.field_media_source',
      'node.field_hero_image' => 'node.post.field_hero_image',
    ] as $storage => $field) {
      FieldStorageConfig::create($sync->read("field.storage.$storage"))->save();
      FieldConfig::create($sync->read("field.field.$field"))->save();
    }
    $this->setUpCurrentUser([], ['access content', 'view media']);
  }

  /**
   * Without credited images there is no line, only cache metadata.
   */
  public function testNoCredits(): void {
    $hero = $this->createImage('Hero');
    $post = $this->createPost($hero, [$this->createImage('Screenshot')]);

    $build = ImageCredits::build($post);
    $this->assertSame('', $this->renderCredits($build));
    // Crediting an image later must show the line, so its tag is there.
    $this->assertContains('media:' . $hero->id(), $build['#cache']['tags']);
  }

  /**
   * Hero and body credits are listed once each, in order, linked to sources.
   */
  public function testCredits(): void {
    $hero = $this->createImage('Hero', 'Photo by Jane Doe on Unsplash', 'https://unsplash.com/photos/abc');
    $embedded = $this->createImage('Embedded', 'Picture courtesy of The LEGO Group');
    $same_credit = $this->createImage('Same credit', 'Picture courtesy of The LEGO Group');
    $uncredited = $this->createImage('Uncredited');
    $post = $this->createPost($hero, [$embedded, $uncredited, $hero, $same_credit]);

    $this->assertSame(
      '<p class="image-credits">Image credits: <a href="https://unsplash.com/photos/abc">Photo by Jane Doe on Unsplash</a>; Picture courtesy of The LEGO Group</p>',
      $this->renderCredits(ImageCredits::build($post)),
    );
  }

  /**
   * Only a body image can be credited too, and a hidden image is left out.
   */
  public function testBodyOnlyAndAccess(): void {
    $hidden = $this->createImage('Hidden', 'Photo by Hidden Person');
    $hidden->setUnpublished()->save();
    $post = $this->createPost(NULL, [$hidden, $this->createImage('Shown', 'Photo by John Roe')]);

    $this->assertSame(
      '<p class="image-credits">Image credits: Photo by John Roe</p>',
      $this->renderCredits(ImageCredits::build($post)),
    );
  }

  /**
   * Renders a build to a string.
   */
  private function renderCredits(array $build): string {
    return trim((string) $this->container->get('renderer')->renderInIsolation($build));
  }

  /**
   * Creates a post with a hero and images embedded in its body.
   *
   * @param \Drupal\media\MediaInterface|null $hero
   *   The hero image.
   * @param \Drupal\media\MediaInterface[] $embedded
   *   The images in the body, in order.
   */
  private function createPost(?MediaInterface $hero, array $embedded): NodeInterface {
    $body = '<p>Intro.</p>';
    foreach ($embedded as $media) {
      $body .= sprintf('<drupal-media data-entity-type="media" data-entity-uuid="%s"></drupal-media><p>More.</p>', $media->uuid());
    }
    return $this->createNode([
      'type' => 'post',
      'field_hero_image' => $hero?->id(),
      'body' => ['value' => $body],
    ]);
  }

  /**
   * Creates an image media item, with a credit and source if given.
   */
  private function createImage(string $name, string $credit = '', string $source = ''): MediaInterface {
    $file = File::create(['uri' => 'public://' . strtolower(str_replace(' ', '-', $name)) . '.png']);
    imagepng(imagecreatetruecolor(4, 4), $file->getFileUri());
    $file->setPermanent();
    $file->save();
    $media = Media::create([
      'bundle' => 'image',
      'name' => $name,
      'field_media_image' => ['target_id' => $file->id(), 'alt' => $name],
      'field_media_credit' => $credit,
      'field_media_source' => $source,
    ]);
    $media->save();
    return $media;
  }

}
