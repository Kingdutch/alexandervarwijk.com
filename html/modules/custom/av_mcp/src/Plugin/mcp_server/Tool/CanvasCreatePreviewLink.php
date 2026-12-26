<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\av_preview\PreviewLinks;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Mcp\Server\ClientGateway;

/**
 * Makes a secret link that shows the draft of a Canvas page.
 */
#[Tool(
  id: 'canvas_create_preview_link',
  label: new TranslatableMarkup('Create a preview link'),
  description: new TranslatableMarkup("Makes a secret link to a Canvas page on alexandervarwijk.com, for someone without an account. Anyone who has the link sees the page's current draft, as the Canvas editor shows it, or the saved page when there is no draft, until the link expires or is revoked. Only make one when Alexander asks for it. Returns the url, which can't be looked up again later, the id to revoke the link by, and when it expires."),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'id' => [
        'type' => 'integer',
        'description' => 'The id of the Canvas page, as canvas_list_targets returns it.',
      ],
      'days' => [
        'type' => 'integer',
        // PreviewLinks::DAYS and DEFAULT_DAYS, written out: tools are also
        // discovered without AV Preview, as in the deploy that installs it.
        'enum' => [1, 7, 30],
        'default' => 7,
        'description' => 'How many days the link works.',
      ],
      'label' => [
        'type' => 'string',
        'maxLength' => 255,
        'description' => 'Whom or what the link is for, to recognise it in the list.',
      ],
    ],
    'required' => ['id'],
  ],
  readOnly: FALSE,
  destructive: FALSE,
  idempotent: FALSE,
  openWorld: FALSE,
)]
final class CanvasCreatePreviewLink extends PreviewLinkToolBase {

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    $page = $this->loadCanvasPage($arguments['id'] ?? NULL);
    $link = $this->previewLinks->create(
      $page,
      (int) ($arguments['days'] ?? PreviewLinks::DEFAULT_DAYS),
      $this->currentUser,
      trim((string) ($arguments['label'] ?? '')),
      mcp: TRUE,
    );
    return ['expires' => date(DATE_ATOM, $link['expires'])] + $link;
  }

}
