<?php

declare(strict_types=1);

namespace Drupal\av_sitemap\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\simple_sitemap\Exception\SkipElementException;

/**
 * Sitemap hooks.
 */
final class SitemapHooks {

  /**
   * Paths that are published but should not be found through the sitemap.
   *
   * The resume is sent by hand and linked from nowhere on the site.
   */
  private const EXCLUDED_ALIASES = ['/resume'];

  /**
   * The system paths of the excluded pages, built on first use.
   *
   * @var string[]|null
   */
  private ?array $excludedPaths = NULL;

  public function __construct(
    private readonly AliasManagerInterface $aliasManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_simple_sitemap_entity_process().
   *
   * Skips the resume, the pages Drupal shows for 403 and 404 errors, and the
   * front page, which the sitemap already lists as "/".
   */
  #[Hook('simple_sitemap_entity_process')]
  public function entityProcess(ContentEntityInterface $entity): void {
    if (in_array('/' . $entity->toUrl()->getInternalPath(), $this->excludedPaths(), TRUE)) {
      throw new SkipElementException();
    }
  }

  /**
   * Returns the system paths of the pages to keep out of the sitemap.
   */
  private function excludedPaths(): array {
    if ($this->excludedPaths === NULL) {
      $site_pages = $this->configFactory->get('system.site')->get('page');
      $paths = [
        ...self::EXCLUDED_ALIASES,
        $site_pages['front'],
        $site_pages['403'],
        $site_pages['404'],
      ];
      $this->excludedPaths = array_map($this->aliasManager->getPathByAlias(...), $paths);
    }
    return $this->excludedPaths;
  }

}
