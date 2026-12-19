<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;

/**
 * Changes an unpublished draft owned by the token's user.
 */
#[Tool(
  id: 'update_draft',
  label: new TranslatableMarkup('Update draft'),
  description: new TranslatableMarkup("Changes an unpublished draft on alexandervarwijk.com that you own. Only the fields you give change. Published or scheduled content and other people's drafts are refused, and this tool can never publish. Returns the draft as get_content does."),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'id' => [
        'type' => 'integer',
        'description' => 'The id of the draft, as returned by create_draft or list_content.',
      ],
      ...self::FIELD_INPUTS,
    ],
    'required' => ['id'],
  ],
  readOnly: FALSE,
  destructive: FALSE,
  idempotent: TRUE,
  openWorld: FALSE,
)]
final class UpdateDraft extends DraftToolBase {

  /**
   * {@inheritdoc}
   */
  protected function permissions(): array {
    return array_map(fn (string $type) => "edit own $type content", self::NODE_TYPES);
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    $id = $arguments['id'] ?? NULL;
    $node = $this->loadViewableNode($id, (string) $id);
    if ($node->isPublished()) {
      throw new ToolCallException(sprintf('Content %s is published. Only unpublished drafts can be changed.', $id));
    }
    // Scheduler would publish the changes without the author seeing them.
    if ($node->hasField('publish_on') && !$node->get('publish_on')->isEmpty()) {
      throw new ToolCallException(sprintf('Content %s is scheduled to be published. Only unscheduled drafts can be changed.', $id));
    }
    if ((int) $node->getOwnerId() !== (int) $this->currentUser->id()) {
      throw new ToolCallException(sprintf('Content %s is not yours. Only your own drafts can be changed.', $id));
    }
    if (!$node->access('update', $this->currentUser)) {
      throw new ToolCallException(sprintf('You may not change content %s.', $id));
    }

    $this->applyInputs($node, $arguments);
    $this->saveDraft($node, 'Updated through MCP.');

    return $this->serializer->serialize($node, $this->currentUser);
  }

}
