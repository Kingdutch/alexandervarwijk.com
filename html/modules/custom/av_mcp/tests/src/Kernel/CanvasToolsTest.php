<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\canvas\Entity\Page;
use Drupal\Core\Config\FileStorage;
use Drupal\mcp_server_tool_bridge\Entity\McpToolConfig;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Canvas tools as config/sync sets them up: drafts only, scoped.
 */
#[Group('av_mcp')]
#[RunTestsInSeparateProcesses]
final class CanvasToolsTest extends McpKernelTestBase {

  /**
   * The Canvas tools Claude may call: they read or change drafts only.
   */
  private const ON = [
    'canvas_add_component',
    'canvas_add_components',
    'canvas_create_page',
    'canvas_delete_component',
    'canvas_get_component_schema',
    'canvas_get_page_tree',
    'canvas_list_auto_saves',
    'canvas_list_components',
    'canvas_list_targets',
    'canvas_move_component',
    'canvas_update_component_props',
    'canvas_update_page_metadata',
  ];

  /**
   * The tools that publish, delete, or change templates or site settings.
   */
  private const OFF = [
    'canvas_bind_component_props',
    'canvas_create_content_template',
    'canvas_create_page_variant',
    'canvas_delete_page',
    'canvas_discard_auto_save',
    'canvas_publish_auto_saves',
    'canvas_set_default_page_variant',
    'canvas_set_homepage',
    'canvas_update_content_template',
    'canvas_update_site_settings',
  ];

  /**
   * The scopes that give a token the Canvas tools.
   */
  private const CANVAS_SCOPES = ['mcp:canvas_create', 'mcp:canvas_edit', 'mcp:canvas_alias'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->enableModules([
      'block',
      'canvas',
      'canvas_tools',
      'ckeditor5',
      'editor',
      'link',
      'media',
      'media_library',
      'mcp_server_tool_bridge',
      'path',
      'tool',
    ]);
    $this->installEntitySchema(Page::ENTITY_TYPE_ID);

    // The Canvas scopes and tool configs exactly as in config/sync.
    $sync = new FileStorage(dirname($this->root) . '/config/sync');
    foreach (self::CANVAS_SCOPES as $name) {
      Oauth2Scope::create($sync->read('simple_oauth.oauth2_scope.' . str_replace(':', '_', $name)))->save();
    }
    foreach ($sync->listAll('mcp_server_tool_bridge.mcp_tool_config.') as $name) {
      McpToolConfig::create($sync->read($name))->save();
    }
    $this->container->get('plugin.manager.mcp_server.tool')->clearCachedDefinitions();

    $this->author = $this->createUser([
      'access content',
      'access mcp server',
      'create canvas_page',
      'create url aliases',
      'edit canvas_page',
      'publish auto-saves',
    ]);
  }

  /**
   * Only the drafts-only tools are on, and a new tool fails this test.
   */
  public function testOffToolsStayOff(): void {
    $this->assertEqualsCanonicalizing([...self::ON, ...self::OFF], array_keys(McpToolConfig::loadMultiple()));

    $offered = [];
    foreach ($this->container->get('plugin.manager.mcp_server.tool')->getDefinitions() as $definition) {
      if (isset($definition->mcpToolConfigId)) {
        $offered[] = $definition->mcpToolConfigId;
      }
    }
    $this->assertEqualsCanonicalizing(self::ON, $offered);
  }

  /**
   * Every Canvas tool needs a Canvas scope, which the read scopes don't give.
   */
  public function testToolsNeedCanvasScopes(): void {
    foreach (McpToolConfig::loadMultiple() as $id => $config) {
      $this->assertSame('required', $config->getThirdPartySetting('mcp_server_oauth', 'authentication_mode'), $id);
      $scopes = $config->getThirdPartySetting('mcp_server_oauth', 'scopes');
      $this->assertNotEmpty($scopes, $id);
      $this->assertEmpty(array_diff($scopes, self::CANVAS_SCOPES), $id);
    }

    // The Canvas scopes are not children of an umbrella: an umbrella grants
    // its children's permissions, so under "mcp" every read-only token
    // would gain them.
    foreach (self::CANVAS_SCOPES as $name) {
      $scope = Oauth2Scope::load(str_replace(':', '_', $name));
      $this->assertNull($scope->getParent(), $name);
      $this->assertFalse($scope->isUmbrella(), $name);
    }
  }

  /**
   * A read-only token can't create a page; a Canvas token creates a draft.
   */
  public function testCreatePageAsDraft(): void {
    $arguments = ['title' => 'Landing', 'path' => '/landing'];

    $this->setCurrentToken(['mcp', 'mcp:drafts']);
    $result = $this->executeTool('tool_api__canvas_create_page', $arguments);
    $this->assertTrue($result->isError);
    $this->assertSame([], Page::loadMultiple());

    // Entity access is cached per user, not per token.
    $this->container->get('entity_type.manager')->getAccessControlHandler(Page::ENTITY_TYPE_ID)->resetCache();
    $this->setCurrentToken(['mcp', ...self::CANVAS_SCOPES]);
    $result = $this->executeTool('tool_api__canvas_create_page', $arguments);
    $this->assertFalse($result->isError, $result->content[0]->text ?? '');
    $pages = Page::loadMultiple();
    $this->assertCount(1, $pages);
    $this->assertFalse(reset($pages)->isPublished());
  }

}
