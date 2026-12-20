<?php

declare(strict_types=1);

namespace Drupal\av;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\node\NodeInterface;
use Drupal\views\Views;

/**
 * Fills the design components that list content.
 *
 * Canvas can't place blocks over MCP, so the components that show the newest
 * posts and talks get them here: a #pre_render callback on every component
 * element (see av_element_info_alter()) runs the posts or talks view and
 * passes its results to the component's template as an extra variable. Core
 * validates only the props a component declares, so these variables don't
 * show up in Canvas as props.
 */
final class ComponentLists implements TrustedCallbackInterface {

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['preRender'];
  }

  /**
   * Pre-render callback for the 'component' element.
   */
  public static function preRender(array $element): array {
    $props = &$element['#props'];
    $cache = CacheableMetadata::createFromRenderArray($element);

    switch ($element['#component'] ?? '') {
      case 'av:posts-list':
        $props['items'] = array_map(self::post(...), self::nodes('posts', (int) ($props['count'] ?? 3), $cache));
        break;

      case 'av:talks-highlight':
        $props['items'] = array_map(self::talk(...), self::nodes('talks', (int) ($props['count'] ?? 3), $cache));
        break;

      case 'av:timeline':
        $props['groups'] = self::timeline(self::nodes('talks', 0, $cache));
        break;

      default:
        return $element;
    }

    $cache->applyTo($element);
    return $element;
  }

  /**
   * Returns the published nodes of a view's default display, newest first.
   *
   * @param string $view_id
   *   The view: posts or talks.
   * @param int $count
   *   How many, or 0 for all.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects the cacheability of the view and the nodes.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The nodes.
   */
  private static function nodes(string $view_id, int $count, CacheableMetadata $cache): array {
    $view = Views::getView($view_id);
    if (!$view || !$view->setDisplay('default')) {
      return [];
    }
    $view->setItemsPerPage($count);
    // The views have a pager: ignore ?page= on the page that shows the list.
    $view->setCurrentPage(0);
    $view->execute();
    $cache->addCacheableDependency($view->display_handler->getCacheMetadata());
    $cache->addCacheTags($view->getCacheTags());

    return array_filter(array_column($view->result, '_entity'), fn ($entity) => $entity instanceof NodeInterface);
  }

  /**
   * The template variables of a post in av:posts-list.
   */
  private static function post(NodeInterface $node): array {
    $created = (int) $node->getCreatedTime();
    $summary = $node->hasField('field_summary') ? (string) $node->get('field_summary')->value : '';
    if ($summary === '' && $node->hasField('body')) {
      $text = trim(html_entity_decode(strip_tags((string) $node->get('body')->value)));
      $summary = Unicode::truncate(preg_replace('/\s+/', ' ', $text), 200, TRUE, TRUE);
    }
    return [
      'title' => $node->label(),
      'url' => $node->toUrl()->toString(),
      'date' => \Drupal::service('date.formatter')->format($created, 'custom', 'M Y'),
      'datetime' => \Drupal::service('date.formatter')->format($created, 'custom', 'Y-m-d'),
      'summary' => $summary,
    ];
  }

  /**
   * The template variables of a talk in av:talks-highlight.
   */
  private static function talk(NodeInterface $node): array {
    $type = self::termLabel($node, 'field_talk_type');
    return [
      'title' => $node->label(),
      'url' => $node->toUrl()->toString(),
      'meta' => implode(' · ', array_filter([
        self::termLabel($node, 'field_talk_event'),
        \Drupal::service('date.formatter')->format((int) $node->getCreatedTime(), 'custom', 'F Y'),
      ])),
      'type' => $type,
      'recording' => $node->hasField('field_recording') && !$node->get('field_recording')->isEmpty(),
      'cover' => self::coverVariant($type),
    ];
  }

  /**
   * The generated cover of a talk card in the talks archive.
   */
  public static function talkCover(NodeInterface $node): array {
    return [
      'variant' => self::coverVariant(self::termLabel($node, 'field_talk_type')),
      'meta' => self::eventAndType($node),
    ];
  }

  /**
   * A talk's event and type, as "Event · Type".
   */
  private static function eventAndType(NodeInterface $node): string {
    return implode(' · ', array_filter([
      self::termLabel($node, 'field_talk_event'),
      self::termLabel($node, 'field_talk_type'),
    ]));
  }

  /**
   * The colour of a talk's generated cover, from its type's label.
   *
   * Blue for presentations, orange for the keynote, navy for the rest
   * (podcasts, panels, MC).
   */
  private static function coverVariant(string $type): string {
    return match (strtolower($type)) {
      'presentation', '' => 'presentation',
      'keynote' => 'keynote',
      default => 'other',
    };
  }

  /**
   * Groups talks in columns of two years for av:timeline, newest first.
   *
   * @param \Drupal\node\NodeInterface[] $talks
   *   The talks, newest first.
   */
  private static function timeline(array $talks): array {
    $by_year = [];
    foreach ($talks as $talk) {
      $year = (int) \Drupal::service('date.formatter')->format((int) $talk->getCreatedTime(), 'custom', 'Y');
      $by_year[$year][] = [
        'title' => $talk->label(),
        'url' => $talk->toUrl()->toString(),
        'meta' => self::eventAndType($talk),
      ];
    }

    $groups = [];
    foreach (array_chunk($by_year, 2, TRUE) as $pair) {
      $years = array_keys($pair);
      $groups[] = [
        'label' => implode(' – ', array_unique([reset($years), end($years)])),
        'items' => array_merge(...array_values($pair)),
      ];
    }
    return $groups;
  }

  /**
   * The label of a node's first referenced term, or ''.
   */
  private static function termLabel(NodeInterface $node, string $field): string {
    if (!$node->hasField($field)) {
      return '';
    }
    return (string) $node->get($field)->entity?->label();
  }

}
