<?php

declare(strict_types=1);

namespace Drupal\av_preview\Hook;

use Drupal\av_preview\PreviewLinks;
use Drupal\canvas\Entity\Page;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Preview link hooks.
 */
final class PreviewHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly RequestStack $requestStack,
    private readonly RouteMatchInterface $routeMatch,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Implements hook_entity_operation().
   */
  #[Hook('entity_operation')]
  public function entityOperation(EntityInterface $entity, CacheableMetadata $cacheability): array {
    if (!$entity instanceof Page) {
      return [];
    }
    $cacheability->addCacheContexts(['user.permissions']);
    if (!$this->currentUser->hasPermission(PreviewLinks::PERMISSION)) {
      return [];
    }
    return [
      'preview_links' => [
        'title' => $this->t('Preview links'),
        'url' => Url::fromRoute('av_preview.page_links', ['canvas_page' => $entity->id()]),
        'weight' => 30,
      ],
    ];
  }

  /**
   * Implements hook_metatag_route_entity().
   *
   * Gives a preview the title, description and image of the draft.
   */
  #[Hook('metatag_route_entity')]
  public function metatagRouteEntity(RouteMatchInterface $route_match): ?Page {
    return $route_match->getRouteName() === 'av_preview.page' ? $route_match->getParameter('page') : NULL;
  }

  /**
   * Implements hook_metatags_alter().
   */
  #[Hook('metatags_alter')]
  public function metatagsAlter(array &$metatags): void {
    if ($this->isPreview()) {
      // These hold the preview's own address, or that of an unpublished page.
      unset($metatags['canonical_url'], $metatags['shortlink'], $metatags['og_url']);
      // The site's default overrides the Referrer-Policy header.
      $metatags['referrer'] = 'no-referrer';
    }
  }

  /**
   * Implements hook_page_attachments_alter().
   */
  #[Hook('page_attachments_alter')]
  public function pageAttachmentsAlter(array &$attachments): void {
    // Error pages share a route, by which the dynamic page cache would else
    // mix up that of a preview link with that of another address.
    $attachments['#cache']['contexts'][] = 'url.path';
    // Simple Analytics records paths, and so would learn the link.
    if ($this->isPreview()) {
      $attachments['#attached']['library'] = array_diff($attachments['#attached']['library'] ?? [], ['simpleanalytics/analytics']);
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for html.
   */
  #[Hook('preprocess_html')]
  public function preprocessHtml(array &$variables): void {
    if ($this->isPreview()) {
      // The image Simple Analytics uses without JavaScript.
      unset($variables['page_bottom']['simpleanalytics']);
    }
    if ($this->routeMatch->getRouteName() === 'av_preview.page') {
      // As Canvas does on the page's own address.
      $variables['attributes']['class'][] = 'canvas-page';
    }
  }

  /**
   * Whether a preview link was asked for, also one that has ended.
   *
   * A mistyped or cut-off link still holds most of a secret, so its 404 must
   * not reach other sites either. That page is rendered in a subrequest.
   */
  private function isPreview(): bool {
    return str_starts_with($this->requestStack->getMainRequest()?->getPathInfo() ?? '', PreviewLinks::PATH);
  }

}
