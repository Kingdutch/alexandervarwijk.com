<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;

/**
 * Creates an unpublished draft owned by the token's user.
 */
#[Tool(
  id: 'create_draft',
  label: new TranslatableMarkup('Create draft'),
  description: new TranslatableMarkup('Creates an unpublished draft of a blog post, page, talk or resource on alexandervarwijk.com, owned by you. Alexander reviews and publishes it himself; this tool can never publish. A post may be saved without its hero image, which is added before publishing. Returns the draft as get_content does.'),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'type' => [
        'type' => 'string',
        'enum' => self::NODE_TYPES,
        'description' => '"post" is a blog post, "page" a landing page.',
      ],
      ...self::FIELD_INPUTS,
    ],
    'required' => ['type', 'title'],
  ],
  readOnly: FALSE,
  destructive: FALSE,
  idempotent: FALSE,
  openWorld: FALSE,
)]
final class CreateDraft extends DraftToolBase {

  /**
   * {@inheritdoc}
   */
  protected function permissions(): array {
    return array_map(fn (string $type) => "create $type content", self::NODE_TYPES);
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    $type = $arguments['type'] ?? NULL;
    if (!in_array($type, self::NODE_TYPES, TRUE)) {
      throw new ToolCallException(sprintf('"type" must be one of: %s.', implode(', ', self::NODE_TYPES)));
    }
    if (!$this->entityTypeManager->getAccessControlHandler('node')->createAccess($type, $this->currentUser)) {
      throw new ToolCallException(sprintf('You may not create a %s.', $type));
    }

    $node = $this->entityTypeManager->getStorage('node')->create([
      'type' => $type,
      'uid' => $this->currentUser->id(),
    ]);
    $this->applyInputs($node, $arguments);
    $this->saveDraft($node, 'Created through MCP.');

    return $this->serializer->serialize($node, $this->currentUser);
  }

}
