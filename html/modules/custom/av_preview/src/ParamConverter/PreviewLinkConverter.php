<?php

declare(strict_types=1);

namespace Drupal\av_preview\ParamConverter;

use Drupal\av_preview\PreviewLinks;
use Drupal\canvas\AutoSave\AutoSaveManager;
use Drupal\canvas\Entity\Page;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\ParamConverter\ParamConverterInterface;
use Symfony\Component\Routing\Route;

/**
 * Turns the secret of a preview link into the page as the editor shows it.
 *
 * Because the draft itself is the route's parameter, Canvas also renders it in
 * the page template that the draft selects.
 */
final class PreviewLinkConverter implements ParamConverterInterface {

  public function __construct(
    private readonly PreviewLinks $previewLinks,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AutoSaveManager $autoSaveManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function convert($value, $definition, $name, array $defaults): ?Page {
    $id = $this->previewLinks->pageId($value);
    $page = $id === NULL ? NULL : $this->entityTypeManager->getStorage(Page::ENTITY_TYPE_ID)->load($id);
    if (!$page instanceof Page) {
      // Answered with "page not found".
      return NULL;
    }
    $draft = $this->autoSaveManager->getAutoSaveEntityForPreview($page)->entity;
    return $draft instanceof Page ? $draft : $page;
  }

  /**
   * {@inheritdoc}
   */
  public function applies($definition, $name, Route $route): bool {
    return ($definition['type'] ?? NULL) === 'av_preview_link';
  }

}
