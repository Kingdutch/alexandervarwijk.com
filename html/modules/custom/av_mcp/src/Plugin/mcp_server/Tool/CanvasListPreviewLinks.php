<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\canvas\Entity\Page;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Mcp\Server\ClientGateway;

/**
 * Lists the preview links that work, without their addresses.
 */
#[Tool(
  id: 'canvas_list_preview_links',
  label: new TranslatableMarkup('List preview links'),
  description: new TranslatableMarkup("Lists the secret preview links to Canvas pages on alexandervarwijk.com that still work, newest first, also those made on the site itself: the page, the label, when and by whom the link was made, whether that was over MCP, when it expires, and the id to revoke it by. The links themselves aren't stored, so they can't be returned: make a new one when a link is lost."),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'page_id' => [
        'type' => 'integer',
        'description' => 'Only the links to the Canvas page with this id.',
      ],
    ],
  ],
  readOnly: TRUE,
  destructive: FALSE,
  idempotent: TRUE,
  openWorld: FALSE,
)]
final class CanvasListPreviewLinks extends PreviewLinkToolBase {

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    $links = $this->previewLinks->list(isset($arguments['page_id']) ? (int) $arguments['page_id'] : NULL);
    $pages = $this->entityTypeManager->getStorage(Page::ENTITY_TYPE_ID)->loadMultiple(array_column($links, 'page'));
    $users = $this->entityTypeManager->getStorage('user')->loadMultiple(array_column($links, 'uid'));
    $result = [];
    foreach ($links as $id => $link) {
      $result[] = [
        'id' => $id,
        'page_id' => $link['page'],
        'page_title' => isset($pages[$link['page']]) ? $pages[$link['page']]->label() : NULL,
        'label' => $link['label'],
        'created' => date(DATE_ATOM, $link['created']),
        'created_by' => isset($users[$link['uid']]) ? $users[$link['uid']]->getDisplayName() : NULL,
        'over_mcp' => $link['mcp'],
        'expires' => date(DATE_ATOM, $link['expires']),
      ];
    }
    return ['links' => $result];
  }

}
