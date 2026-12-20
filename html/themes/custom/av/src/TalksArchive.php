<?php

declare(strict_types=1);

namespace Drupal\av;

use Drupal\Core\Url;

/**
 * The talks archive at /talks: filter chips with counts, and years.
 *
 * The view's exposed filters (type, event, recording) still read the query
 * string, so their URLs keep working. The theme shows them as links instead
 * of the form, so they work without JavaScript and need no contrib module.
 */
final class TalksArchive {

  /**
   * The query string keys of the view's exposed filters.
   */
  private const KEYS = ['type', 'event', 'recording'];

  /**
   * Replaces the exposed form with the filter chips.
   *
   * @param array $variables
   *   The views_view template variables.
   */
  public static function preprocessView(array &$variables): void {
    $view = $variables['view'];
    $input = array_filter(
      array_intersect_key($view->getExposedInput(), array_flip(self::KEYS)),
      fn ($value) => is_scalar($value) && $value !== '' && $value !== 'All',
    );
    $type = (string) ($input['type'] ?? '');
    $event = (string) ($input['event'] ?? '');
    $recording = isset($input['recording']);

    // Counts per type follow the other filters, so a chip never promises
    // more talks than it shows.
    $counts = self::countByType($event, $recording);
    $storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');

    $types = [[
      'label' => t('All'),
      'count' => array_sum($counts),
      'url' => self::url($input, ['type' => NULL]),
      'current' => $type === '',
    ]];
    foreach ($storage->loadTree('talk_types', 0, 1, TRUE) as $term) {
      $count = $counts[$term->id()] ?? 0;
      $current = $type === (string) $term->id();
      if ($count || $current) {
        $types[] = [
          'label' => $term->label(),
          'count' => $count,
          'url' => self::url($input, ['type' => $term->id()]),
          'current' => $current,
        ];
      }
    }

    $event_term = $event !== '' ? $storage->load($event) : NULL;

    $variables['exposed'] = [
      '#type' => 'inline_template',
      '#template' => "{% include '@av/partials/talk-filters.html.twig' %}",
      '#context' => [
        'types' => $types,
        'recording' => [
          'current' => $recording,
          'url' => self::url($input, ['recording' => $recording ? NULL : 1]),
        ],
        'event' => $event_term ? [
          'label' => $event_term->label(),
          'url' => self::url($input, ['event' => NULL]),
        ] : NULL,
      ],
      '#attached' => ['library' => ['av/talks-archive']],
      '#cache' => [
        'contexts' => ['url.query_args', 'user.node_grants:view'],
        'tags' => ['node_list:talk', 'taxonomy_term_list:talk_types', 'taxonomy_term_list:talk_event'],
      ],
    ];
  }

  /**
   * Groups the rows by year, newest first, as the view sorts them.
   *
   * @param array $variables
   *   The views_view_unformatted template variables.
   */
  public static function preprocessRows(array &$variables): void {
    $years = [];
    foreach ($variables['rows'] as $index => $row) {
      $node = $variables['view']->result[$index]->_entity;
      $year = \Drupal::service('date.formatter')->format((int) $node->getCreatedTime(), 'custom', 'Y');
      $years[$year][] = $row;
    }
    $variables['years'] = $years;
  }

  /**
   * Counts the published talks per type, with the event and recording filters.
   *
   * @return int[]
   *   Counts keyed by term ID; talks without a type under the key 0.
   */
  private static function countByType(string $event, bool $recording): array {
    $query = \Drupal::entityQueryAggregate('node')
      ->accessCheck(TRUE)
      ->condition('type', 'talk')
      ->condition('status', 1)
      ->groupBy('field_talk_type.target_id')
      ->aggregate('nid', 'COUNT');
    if ($event !== '') {
      $query->condition('field_talk_event.target_id', $event);
    }
    if ($recording) {
      $query->exists('field_recording');
    }

    $counts = [];
    foreach ($query->execute() as $row) {
      $counts[(int) $row['field_talk_type_target_id']] = (int) $row['nid_count'];
    }
    return $counts;
  }

  /**
   * The archive's URL with the current filters, some changed.
   *
   * @param array $input
   *   The current filters.
   * @param array $changes
   *   Filters to set, or to drop with NULL.
   */
  private static function url(array $input, array $changes): string {
    $query = array_filter(array_merge($input, $changes), fn ($value) => $value !== NULL);
    return Url::fromRoute('view.talks.page_1', [], ['query' => $query])->toString();
  }

}
