<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\canvas\AutoSave\AutoSaveManager;
use Drupal\canvas\Entity\Page;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Returns a Canvas page's current draft with the props of its components.
 *
 * The draft is the page's auto-save, which is what the Canvas editor shows,
 * or the saved page when it has none. The result is what
 * `drush av_mcp:canvas-import` reads to rebuild the page on a local copy.
 */
#[Tool(
  id: 'canvas_export_page',
  label: new TranslatableMarkup('Export Canvas page'),
  description: new TranslatableMarkup('Returns the current draft of a Canvas page on alexandervarwijk.com, as the Canvas editor shows it: its title, description, URL alias, status and image, and its components with their props. Each component has its uuid, component_id, component_version, parent_uuid and slot (empty for root components), label and inputs, the prop values as Canvas stores them. Images and other referenced entities are given by id. "draft" says whether the page has unpublished changes.'),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'id' => [
        'type' => 'integer',
        'description' => 'The id of the Canvas page, as canvas_list_targets returns it.',
      ],
    ],
    'required' => ['id'],
  ],
  readOnly: TRUE,
  destructive: FALSE,
  idempotent: TRUE,
  openWorld: FALSE,
)]
final class CanvasExportPage extends ContentToolBase {

  /**
   * The permission the tool needs, which only the mcp:canvas_read scope gives.
   */
  public const PERMISSION = 'export canvas_page drafts';

  /**
   * Reads the pages' auto-saves.
   */
  private AutoSaveManager $autoSaveManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->autoSaveManager = $container->get(AutoSaveManager::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function checkAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, self::PERMISSION);
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    $page = $this->entityTypeManager->getStorage(Page::ENTITY_TYPE_ID)->load($arguments['id'] ?? 0);
    if (!$page instanceof Page) {
      throw new ToolCallException(sprintf('No Canvas page found for "%s".', $arguments['id'] ?? ''));
    }

    $auto_save = $this->autoSaveManager->getAutoSaveEntity($page);
    $draft = !$auto_save->isEmpty() && $auto_save->entity instanceof Page;
    if ($draft) {
      $page = $auto_save->entity;
    }

    $components = [];
    foreach ($page->getComponentTree()->getValue() as $item) {
      $components[] = [
        'uuid' => $item['uuid'],
        'component_id' => $item['component_id'],
        'component_version' => $item['component_version'],
        'parent_uuid' => $item['parent_uuid'] ?? NULL,
        'slot' => $item['slot'] ?? NULL,
        'label' => $item['label'] ?? NULL,
        'inputs' => json_decode($item['inputs'], TRUE),
      ];
    }

    return [
      'id' => (int) $page->id(),
      'uuid' => $page->uuid(),
      'title' => $page->label(),
      'description' => $page->get('description')->value,
      'alias' => $page->get('path')->alias,
      'status' => $page->isPublished() ? 'published' : 'unpublished',
      'page_variant' => $page->get('page_variant')->value,
      'image' => $page->get('image')->isEmpty() ? NULL : (int) $page->get('image')->target_id,
      'draft' => $draft,
      'components' => $components,
    ];
  }

}
