<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;

/**
 * Ends a preview link before it expires.
 */
#[Tool(
  id: 'canvas_revoke_preview_link',
  label: new TranslatableMarkup('Revoke a preview link'),
  description: new TranslatableMarkup("Ends a secret preview link to a Canvas page on alexandervarwijk.com: whoever opens it gets a 'page not found' at once. This can't be undone, but a new link can be made. The page and its draft don't change."),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'id' => [
        'type' => 'string',
        'description' => 'The id of the link, as canvas_list_preview_links and canvas_create_preview_link return it. Not the link itself, nor the id of the page.',
      ],
    ],
    'required' => ['id'],
  ],
  readOnly: FALSE,
  destructive: TRUE,
  idempotent: FALSE,
  openWorld: FALSE,
)]
final class CanvasRevokePreviewLink extends PreviewLinkToolBase {

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    $id = (string) ($arguments['id'] ?? '');
    if (!$this->previewLinks->revoke($id)) {
      throw new ToolCallException('There is no preview link with this id. It may have expired or been revoked already: canvas_list_preview_links lists the ones that work.');
    }
    return ['id' => $id, 'revoked' => TRUE];
  }

}
