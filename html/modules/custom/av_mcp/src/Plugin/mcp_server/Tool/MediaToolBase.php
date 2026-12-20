<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\image\Entity\ImageStyle;
use Drupal\mcp_server\Plugin\ToolPluginBase;
use Drupal\media\MediaInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shared plumbing for the tools that list and upload media.
 */
abstract class MediaToolBase extends ToolPluginBase {

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function defaultConfiguration(): array {
    // Tools ship disabled in mcp_server; ours should be available as soon as
    // the module is enabled.
    return ['enabled' => TRUE];
  }

  /**
   * Returns what the tools give for a media item.
   *
   * @return array{id: int, name: string, bundle: string, alt: ?string, thumbnail_url: ?string, created: string}
   *   The item: alt is the source image's alt text, for image media only.
   */
  protected function summarize(MediaInterface $media): array {
    $source_field = $media->getSource()->getConfiguration()['source_field'];
    $source = $media->get($source_field)->first();
    $thumbnail = $media->get('thumbnail')->entity;
    return [
      'id' => (int) $media->id(),
      'name' => $media->getName(),
      'bundle' => $media->bundle(),
      'alt' => $source?->getFieldDefinition()->getType() === 'image' ? $source->get('alt')->getValue() : NULL,
      'thumbnail_url' => $thumbnail ? ImageStyle::load('thumbnail')->buildUrl($thumbnail->getFileUri()) : NULL,
      'created' => date(DATE_ATOM, (int) $media->getCreatedTime()),
    ];
  }

}
