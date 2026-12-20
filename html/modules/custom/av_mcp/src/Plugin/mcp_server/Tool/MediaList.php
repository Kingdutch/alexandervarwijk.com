<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Drupal\media\MediaInterface;
use Mcp\Server\ClientGateway;

/**
 * Lists the media library's items.
 */
#[Tool(
  id: 'media_list',
  label: new TranslatableMarkup('List media'),
  description: new TranslatableMarkup('Lists the images and other media in the media library of alexandervarwijk.com, newest first, with their alt text and a thumbnail. To put an image on a Canvas component, give its id as the value of the component\'s image prop in tool_api__canvas_update_component_props, for example {"headshot": 12}.'),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'name' => [
        'type' => 'string',
        'description' => 'Only return media whose name contains this text.',
      ],
      'bundle' => [
        'type' => 'string',
        'description' => 'Only return media of this type, such as "image".',
      ],
      'limit' => [
        'type' => 'integer',
        'minimum' => 1,
        'maximum' => 100,
        'default' => 25,
      ],
      'offset' => [
        'type' => 'integer',
        'minimum' => 0,
        'default' => 0,
      ],
    ],
  ],
  readOnly: TRUE,
  destructive: FALSE,
  idempotent: TRUE,
  openWorld: FALSE,
)]
final class MediaList extends MediaToolBase {

  /**
   * {@inheritdoc}
   */
  public function checkAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'view media');
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    $limit = max(1, min(100, (int) ($arguments['limit'] ?? 25)));
    $offset = max(0, (int) ($arguments['offset'] ?? 0));

    $storage = $this->entityTypeManager->getStorage('media');
    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->sort('created', 'DESC')
      ->sort('mid', 'DESC');
    if (($arguments['name'] ?? '') !== '') {
      $query->condition('name', $arguments['name'], 'CONTAINS');
    }
    if (($arguments['bundle'] ?? '') !== '') {
      $query->condition('bundle', $arguments['bundle']);
    }

    // As in list_content: entity queries don't filter unpublished items the
    // account can't see, so apply view access before paging.
    $items = array_values(array_filter(
      $storage->loadMultiple($query->execute()),
      fn (MediaInterface $media) => $media->access('view', $this->currentUser),
    ));

    return [
      'total' => count($items),
      'offset' => $offset,
      'items' => array_map($this->summarize(...), array_slice($items, $offset, $limit)),
    ];
  }

}
