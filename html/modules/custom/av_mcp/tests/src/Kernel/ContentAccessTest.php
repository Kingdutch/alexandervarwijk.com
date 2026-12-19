<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\consumers\Entity\Consumer;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\NodeInterface;
use Drupal\simple_oauth\Authentication\TokenAuthUser;
use Drupal\simple_oauth\Entities\ClientEntity;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Entity\Oauth2Token;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\node\Traits\NodeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests which content the tools return to an OAuth token.
 */
#[Group('av_mcp')]
#[RunTestsInSeparateProcesses]
final class ContentAccessTest extends KernelTestBase {

  use ContentTypeCreationTrait;
  use NodeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'av_mcp',
    'consumers',
    'field',
    'file',
    'filter',
    'image',
    'mcp_server',
    'mcp_server_oauth',
    'node',
    'options',
    'path_alias',
    'serialization',
    'simple_oauth',
    'simple_oauth_21',
    'simple_oauth_client_registration',
    'simple_oauth_server_metadata',
    'system',
    'text',
    'text_with_summary',
    'user',
  ];

  /**
   * The author whose token is tested.
   *
   * It may bypass node access, so only the token's scopes keep it from
   * seeing other authors' drafts.
   */
  private UserInterface $author;

  /**
   * The client the tokens are issued to.
   */
  private Consumer $client;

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
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'node', 'user']);
    $this->createContentType(['type' => 'post']);

    // The scopes as in config/sync: an umbrella with one permission each.
    $this->createScope('mcp', umbrella: TRUE);
    $this->createScope('mcp:access', 'access mcp server', 'mcp');
    $this->createScope('mcp:content', 'access content', 'mcp');
    $this->createScope('mcp:unpublished', 'view own unpublished content', 'mcp');

    $this->client = Consumer::create([
      'client_id' => 'test_client',
      'label' => 'Test client',
    ]);
    $this->client->save();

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
   * Creates an OAuth scope.
   */
  private function createScope(string $name, ?string $permission = NULL, ?string $parent = NULL, bool $umbrella = FALSE): void {
    $scope = Oauth2Scope::create([
      'id' => str_replace(':', '_', $name),
      'name' => $name,
      'description' => $name,
      'grant_types' => [
        'authorization_code' => ['status' => TRUE, 'description' => $name],
      ],
      'umbrella' => $umbrella,
      'parent' => $parent,
    ] + ($permission === NULL ? [] : [
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_PERMISSION,
      'granularity_configuration' => ['permission' => $permission],
    ]));
    $scope->save();
  }

  /**
   * Makes a token the author authorized with the given scopes current.
   *
   * @param list<string> $scopes
   *   The scope ids.
   */
  private function setCurrentToken(array $scopes): TokenAuthUser {
    $token = Oauth2Token::create([
      'bundle' => 'access_token',
      'value' => $this->randomMachineName(),
      'client' => $this->client,
      'auth_user_id' => $this->author->id(),
      'scopes' => array_map(fn (string $id) => ['scope_id' => str_replace(':', '_', $id)], $scopes),
      'expire' => \Drupal::time()->getRequestTime() + 300,
    ]);
    $token->save();
    $account = new TokenAuthUser(
      $this->container->get('permission_checker'),
      $token,
      $this->container->get('psr7.http_message_factory'),
      $this->container->get('request_stack'),
      new ClientEntity($this->client),
    );
    $this->setCurrentUser($account);
    return $account;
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

  /**
   * Runs a tool as the current user.
   */
  private function executeTool(string $id, array $arguments): array {
    $tool = $this->container->get('plugin.manager.mcp_server.tool')->createInstance($id);
    return $tool->execute($arguments, $this->createMock(ClientGateway::class));
  }

}
