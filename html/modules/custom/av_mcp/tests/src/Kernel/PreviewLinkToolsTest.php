<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\av_preview\PreviewLinks;
use Drupal\canvas\Entity\Page;
use Drupal\Core\Config\FileStorage;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\Tests\mcp_server\Kernel\Traits\StdioSessionTrait;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests making, listing and revoking preview links over MCP.
 */
#[Group('av_mcp')]
#[RunTestsInSeparateProcesses]
final class PreviewLinkToolsTest extends McpKernelTestBase {

  use StdioSessionTrait;

  /**
   * The tools that only mcp:canvas_share gives.
   */
  private const TOOLS = [
    'canvas_create_preview_link',
    'canvas_list_preview_links',
    'canvas_revoke_preview_link',
  ];

  /**
   * The page that is shared.
   */
  private Page $page;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->enableModules([
      'av_preview',
      'block',
      'canvas',
      'ckeditor5',
      'editor',
      'link',
      'media',
      'media_library',
      'path',
    ]);
    $this->installEntitySchema('media');
    $this->installEntitySchema(Page::ENTITY_TYPE_ID);
    $this->installConfig(['canvas', 'mcp_server', 'system']);
    // The scopes as in config/sync.
    $sync = new FileStorage(dirname($this->root) . '/config/sync');
    foreach (['mcp_canvas_share', 'mcp_canvas_read', 'mcp_canvas_edit'] as $id) {
      Oauth2Scope::create($sync->read("simple_oauth.oauth2_scope.$id"))->save();
    }
    $this->author = $this->createUser([
      'access content',
      'access mcp server',
      'edit canvas_page',
      'export canvas_page drafts',
      PreviewLinks::PERMISSION,
    ], 'author');
    $this->page = Page::create(['title' => 'Landing', 'status' => FALSE]);
    $this->page->save();
  }

  /**
   * The tools are offered with their own scope, and with no other.
   */
  public function testScope(): void {
    // Under an umbrella every token holding the umbrella would gain it.
    $scope = Oauth2Scope::load('mcp_canvas_share');
    $this->assertNull($scope->getParent());
    $this->assertFalse($scope->isUmbrella());

    $list_and_call = [
      ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
      [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => [
          'name' => 'canvas_create_preview_link',
          'arguments' => ['id' => (int) $this->page->id()],
        ],
      ],
    ];
    $offered = fn (array $responses) => array_values(array_intersect(array_column($responses[2]['result']['tools'], 'name'), self::TOOLS));

    $token = $this->setCurrentToken(['mcp', 'mcp:drafts', 'mcp:canvas_read', 'mcp:canvas_edit']);
    $responses = $this->runStdioSession($token, $list_and_call);
    $this->assertSame([], $offered($responses));
    $this->assertStringContainsString('Tool not found', $responses[3]['error']['message']);
    $this->assertSame([], $this->container->get(PreviewLinks::class)->list());

    $responses = $this->runStdioSession($this->setCurrentToken(['mcp', 'mcp:canvas_share']), $list_and_call);
    $this->assertEqualsCanonicalizing(self::TOOLS, $offered($responses));
    $this->assertFalse($responses[3]['result']['isError']);
    $this->assertCount(1, $this->container->get(PreviewLinks::class)->list());
  }

  /**
   * A link is made, listed without its secret, and revoked by its id.
   */
  public function testCreateListRevoke(): void {
    $other = Page::create(['title' => 'Other', 'status' => FALSE]);
    $other->save();
    $on_site = $this->container->get(PreviewLinks::class)->create($other, 1, $this->author);
    $this->setCurrentToken(['mcp', 'mcp:canvas_share']);
    $now = \Drupal::time()->getRequestTime();

    $link = $this->executeTool('canvas_create_preview_link', ['id' => $this->page->id(), 'label' => ' For Jane ']);
    $this->assertMatchesRegularExpression('#^http://localhost/preview/[A-Za-z0-9_-]{43}$#', $link['url']);
    $this->assertSame(date(DATE_ATOM, $now + 7 * 86400), $link['expires']);
    $token = basename($link['url']);

    $list = $this->executeTool('canvas_list_preview_links', []);
    $this->assertEqualsCanonicalizing([$link['id'], $on_site['id']], array_column($list['links'], 'id'));
    $this->assertStringNotContainsString($token, json_encode($list));
    $this->assertStringNotContainsString(basename($on_site['url']), json_encode($list));
    $this->assertStringNotContainsString('preview\/', json_encode($list));

    $this->assertSame([
      'links' => [
        [
          'id' => $link['id'],
          'page_id' => (int) $this->page->id(),
          'page_title' => 'Landing',
          'label' => 'For Jane',
          'created' => date(DATE_ATOM, $now),
          'created_by' => 'author',
          'over_mcp' => TRUE,
          'expires' => $link['expires'],
        ],
      ],
    ], $this->executeTool('canvas_list_preview_links', ['page_id' => $this->page->id()]));
    $this->assertFalse($this->executeTool('canvas_list_preview_links', ['page_id' => $other->id()])['links'][0]['over_mcp']);

    // The id doesn't open the page.
    $this->assertSame(404, $this->statusOf('/preview/' . $link['id']));
    $this->assertSame(200, $this->statusOf("/preview/$token"));
    $this->assertSame(['id' => $link['id'], 'revoked' => TRUE], $this->executeTool('canvas_revoke_preview_link', ['id' => $link['id']]));
    $this->assertSame(404, $this->statusOf("/preview/$token"));
    $this->assertSame([$on_site['id']], array_column($this->executeTool('canvas_list_preview_links', [])['links'], 'id'));
  }

  /**
   * An unknown page, a wrong number of days and an unknown link are refused.
   */
  public function testRefusals(): void {
    $this->setCurrentToken(['mcp', 'mcp:canvas_share']);
    foreach ([
      ['canvas_create_preview_link', ['id' => 999], 'No Canvas page found for "999".'],
      ['canvas_revoke_preview_link', ['id' => 'unknown'], 'There is no preview link with this id.'],
      ['canvas_revoke_preview_link', [], 'There is no preview link with this id.'],
    ] as [$tool, $arguments, $message]) {
      try {
        $this->executeTool($tool, $arguments);
        $this->fail("$tool should have refused.");
      }
      catch (ToolCallException $e) {
        $this->assertStringContainsString($message, $e->getMessage());
      }
    }
    // The input schema limits the days.
    $responses = $this->runStdioSession($this->setCurrentToken(['mcp', 'mcp:canvas_share']), [
      [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => [
          'name' => 'canvas_create_preview_link',
          'arguments' => ['id' => (int) $this->page->id(), 'days' => 365],
        ],
      ],
    ]);
    $this->assertStringContainsString('days', json_encode($responses[2]));
    $this->assertTrue(isset($responses[2]['error']) || $responses[2]['result']['isError']);
    $this->assertSame([], $this->container->get(PreviewLinks::class)->list());
  }

  /**
   * Requests a path and returns the status of the response.
   */
  private function statusOf(string $path): int {
    return $this->container->get('http_kernel')->handle(Request::create($path))->getStatusCode();
  }

}
