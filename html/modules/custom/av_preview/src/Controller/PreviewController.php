<?php

declare(strict_types=1);

namespace Drupal\av_preview\Controller;

use Drupal\canvas\Entity\Page;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Shows the page a preview link opens.
 */
final class PreviewController implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Renders the page.
   */
  public function view(Page $page): array {
    $build = $this->entityTypeManager->getViewBuilder(Page::ENTITY_TYPE_ID)->view($page);
    // Without cache keys, the draft can't end up in the render cache, where
    // the public page would find it.
    $build['#cache'] = ['max-age' => 0];
    return $build;
  }

}
