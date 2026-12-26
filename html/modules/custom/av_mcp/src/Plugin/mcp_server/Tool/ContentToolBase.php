<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\av_mcp\ContentSerializer;
use Drupal\canvas\Entity\Page;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_server\Plugin\ToolPluginBase;
use Drupal\node\NodeInterface;
use Mcp\Server\Exception\ToolCallException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shared plumbing for the tools that read site content.
 */
abstract class ContentToolBase extends ToolPluginBase {

  /**
   * The node types that are exposed to MCP clients.
   */
  protected const NODE_TYPES = ['post', 'page', 'talk', 'resource'];

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Turns nodes into the arrays the tools return.
   */
  protected ContentSerializer $serializer;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->serializer = $container->get(ContentSerializer::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function defaultConfiguration(): array {
    // Tools ship disabled in mcp_server; ours should be available as soon as
    // the module is enabled.
    return ['enabled' => TRUE];
  }

  /**
   * {@inheritdoc}
   */
  public function checkAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'access content');
  }

  /**
   * Loads a node of an exposed type that the current user may view.
   *
   * @param int|string|null $id
   *   The node id.
   * @param string $label
   *   How the content was asked for, for the error message.
   */
  protected function loadViewableNode(int|string|null $id, string $label): NodeInterface {
    $node = $id !== NULL ? $this->entityTypeManager->getStorage('node')->load($id) : NULL;
    // Don't reveal whether content exists when the account can't view it.
    if (!$node instanceof NodeInterface || !in_array($node->bundle(), self::NODE_TYPES, TRUE) || !$node->access('view', $this->currentUser)) {
      throw new ToolCallException(sprintf('No content found for "%s".', $label));
    }
    return $node;
  }

  /**
   * Loads a Canvas page, whatever its status.
   */
  protected function loadCanvasPage(int|string|null $id): Page {
    $page = $this->entityTypeManager->getStorage(Page::ENTITY_TYPE_ID)->load($id ?? 0);
    if (!$page instanceof Page) {
      throw new ToolCallException(sprintf('No Canvas page found for "%s".', $id ?? ''));
    }
    return $page;
  }

}
