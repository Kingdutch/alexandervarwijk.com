<?php

declare(strict_types=1);

namespace Drupal\av;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;

/**
 * Builds the "Image credits" line at the end of a post.
 *
 * It lists the credit of each image the post shows, the hero first and then
 * the images embedded in its body, in the order they appear. A credit links
 * to the image's source when it has one. Images without a credit, and
 * repeated credits, are left out; without any credit there is no line.
 */
final class ImageCredits {

  /**
   * Finds the media a body embeds, as the media_embed filter does.
   */
  private const EMBED = '/<drupal-media\b[^>]*\bdata-entity-uuid="([^"]+)"/';

  /**
   * Returns the credits line for a post, or only its cache metadata.
   */
  public static function build(NodeInterface $node): array {
    $cache = new CacheableMetadata();
    $credits = [];
    foreach (self::images($node) as $media) {
      $access = $media->access('view', NULL, TRUE);
      $cache->addCacheableDependency($media)->addCacheableDependency($access);
      if (!$access->isAllowed() || !$media->hasField('field_media_credit')) {
        continue;
      }
      $text = trim((string) $media->get('field_media_credit')->value);
      if ($text === '') {
        continue;
      }
      $url = $media->get('field_media_source')->first()?->getUrl()->toString();
      $credits[$text . "\n" . $url] = ['text' => $text, 'url' => $url];
    }

    $build = [];
    if ($credits) {
      $build = [
        '#type' => 'inline_template',
        '#template' => '<p class="image-credits">Image credits: {% for credit in credits %}{% if credit.url %}<a href="{{ credit.url }}">{{ credit.text }}</a>{% else %}{{ credit.text }}{% endif %}{{ loop.last ? "" : "; " }}{% endfor %}</p>',
        '#context' => ['credits' => array_values($credits)],
        '#attached' => ['library' => ['av/image-credits']],
      ];
    }
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Returns the post's hero and body images, without duplicates.
   *
   * @return \Drupal\media\MediaInterface[]
   *   The media, keyed by id.
   */
  private static function images(NodeInterface $node): array {
    $images = [];
    foreach ($node->get('field_hero_image')->referencedEntities() as $media) {
      $images[$media->id()] = $media;
    }
    preg_match_all(self::EMBED, (string) $node->get('body')->value, $matches);
    $repository = \Drupal::service('entity.repository');
    foreach ($matches[1] as $uuid) {
      if ($media = $repository->loadEntityByUuid('media', $uuid)) {
        $images[$media->id()] = $media;
      }
    }
    return array_filter($images, fn (MediaInterface $media) => $media->bundle() === 'image');
  }

}
