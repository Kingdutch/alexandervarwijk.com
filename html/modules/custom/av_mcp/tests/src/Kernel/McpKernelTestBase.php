<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\consumers\Entity\Consumer;
use Drupal\KernelTests\KernelTestBase;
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

/**
 * Runs the tools as an author's OAuth token, with the scopes of config/sync.
 */
abstract class McpKernelTestBase extends KernelTestBase {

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
    'datetime',
    'field',
    'file',
    'filter',
    'image',
    'mcp_server',
    'mcp_server_oauth',
    'node',
    'options',
    'path_alias',
    'scheduler',
    'serialization',
    'simple_oauth',
    'simple_oauth_21',
    'simple_oauth_client_registration',
    'simple_oauth_server_metadata',
    'system',
    'text',
    'text_with_summary',
    'user',
    'views',
  ];

  /**
   * The author whose token is tested.
   */
  protected UserInterface $author;

  /**
   * The client the tokens are issued to.
   */
  private Consumer $client;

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

    // The scopes as in config/sync: umbrellas with one permission each.
    $this->createScope('mcp', umbrella: TRUE);
    $this->createScope('mcp:access', 'access mcp server', 'mcp');
    $this->createScope('mcp:content', 'access content', 'mcp');
    $this->createScope('mcp:unpublished', 'view own unpublished content', 'mcp');
    $this->createScope('mcp:drafts', umbrella: TRUE);
    $this->createScope('mcp:drafts:create-post', 'create post content', 'mcp_drafts');
    $this->createScope('mcp:drafts:edit-post', 'edit own post content', 'mcp_drafts');
    $this->createScope('mcp:drafts:format', 'use text format content_authoring', 'mcp_drafts');

    $this->client = Consumer::create([
      'client_id' => 'test_client',
      'label' => 'Test client',
    ]);
    $this->client->save();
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
   *   The scope names.
   */
  protected function setCurrentToken(array $scopes): TokenAuthUser {
    $token = Oauth2Token::create([
      'bundle' => 'access_token',
      'value' => $this->randomMachineName(),
      'client' => $this->client,
      'auth_user_id' => $this->author->id(),
      'scopes' => array_map(fn (string $name) => ['scope_id' => str_replace(':', '_', $name)], $scopes),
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
   * Runs a tool as the current user.
   */
  protected function executeTool(string $id, array $arguments): array {
    $tool = $this->container->get('plugin.manager.mcp_server.tool')->createInstance($id);
    return $tool->execute($arguments, $this->createMock(ClientGateway::class));
  }

}
