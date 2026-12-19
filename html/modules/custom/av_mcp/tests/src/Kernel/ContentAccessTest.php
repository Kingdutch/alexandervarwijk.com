<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\node\NodeInterface;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests which content the tools return to an OAuth token.
 */
#[Group('av_mcp')]
#[RunTestsInSeparateProcesses]
final class ContentAccessTest extends McpKernelTestBase {

  /**
   * Node ids by name.
   *
   * @var array<string, int>
   */
  private array $nodes;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // The author may bypass node access, so only the token's scopes keep it
    // from seeing other authors' drafts.
    $this->author = $this->createUser([
      'access content',
      'access mcp server',
      'bypass node access',
      'view own unpublished content',
    ]);
    $other = $this->createUser(['access content', 'view own unpublished content']);

    $posts = [
      'own draft' => [$this->author, NodeInterface::NOT_PUBLISHED],
      'other draft' => [$other, NodeInterface::NOT_PUBLISHED],
      'published' => [$other, NodeInterface::PUBLISHED],
    ];
    foreach ($posts as $name => [$owner, $status]) {
      $node = $this->createNode(['type' => 'post', 'uid' => $owner->id(), 'status' => $status]);
      $this->nodes[$name] = (int) $node->id();
    }
  }

  /**
   * A token sees its user's own drafts, but not other authors' drafts.
   */
  public function testDrafts(): void {
    $this->setCurrentToken(['mcp']);

    $this->assertEqualsCanonicalizing(
      [$this->nodes['own draft'], $this->nodes['published']],
      $this->listContent(),
    );
    $this->assertSame($this->nodes['own draft'], $this->getContent($this->nodes['own draft'])['id']);

    $this->expectException(ToolCallException::class);
    $this->expectExceptionMessage(sprintf('No content found for "%d".', $this->nodes['other draft']));
    $this->getContent($this->nodes['other draft']);
  }

  /**
   * Without a token the author's role would show every draft.
   */
  public function testWithoutToken(): void {
    $this->setCurrentUser($this->author);
    $this->assertEqualsCanonicalizing(array_values($this->nodes), $this->listContent());
  }

  /**
   * A token is limited to the permissions of the scopes it was granted.
   */
  public function testScopeNarrowing(): void {
    $account = $this->setCurrentToken(['mcp:content']);

    $this->assertFalse($account->hasPermission('access mcp server'));
    $this->assertTrue($account->hasPermission('access content'));
    $this->assertSame([$this->nodes['published']], $this->listContent());
  }

  /**
   * Runs list_content and returns the ids it lists.
   *
   * @return list<int>
   *   The node ids.
   */
  private function listContent(): array {
    $result = $this->executeTool('list_content', []);
    return array_column($result['items'], 'id');
  }

  /**
   * Runs get_content for a node id.
   */
  private function getContent(int $id): array {
    return $this->executeTool('get_content', ['id' => $id]);
  }

}
