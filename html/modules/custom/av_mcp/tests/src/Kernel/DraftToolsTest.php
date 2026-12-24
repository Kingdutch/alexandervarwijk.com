<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\av_mcp\EventSubscriber\ResourceMetadataSubscriber;
use Drupal\Core\Config\FileStorage;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\pathauto\Entity\PathautoPattern;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that create_draft and update_draft only write the token's own drafts.
 */
#[Group('av_mcp')]
#[RunTestsInSeparateProcesses]
final class DraftToolsTest extends McpKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // As on the site, every authenticated user may use the body's format.
    FilterFormat::create(['format' => 'content_authoring', 'name' => 'Content Authoring'])->save();
    $this->grantPermissions(Role::load(RoleInterface::AUTHENTICATED_ID), ['use text format content_authoring']);

    // As on the site, a post's body is required and its summary isn't.
    FieldStorageConfig::loadByName('node', 'body')->delete();
    FieldStorageConfig::create([
      'field_name' => 'body',
      'entity_type' => 'node',
      'type' => 'text_long',
    ])->save();
    FieldConfig::create([
      'field_name' => 'body',
      'entity_type' => 'node',
      'bundle' => 'post',
      'required' => TRUE,
      'settings' => ['allowed_formats' => ['content_authoring']],
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_summary',
      'entity_type' => 'node',
      'type' => 'string_long',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_summary',
      'entity_type' => 'node',
      'bundle' => 'post',
    ])->save();

    // As on the site, a post needs a hero image to be valid.
    FieldStorageConfig::create([
      'field_name' => 'field_hero_image',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'user'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_hero_image',
      'entity_type' => 'node',
      'bundle' => 'post',
      'required' => TRUE,
    ])->save();

    // The author may edit any post and bypass node access, so only the
    // tools and the token's scopes keep it from other authors' content.
    $this->author = $this->createUser([
      'access content',
      'access mcp server',
      'bypass node access',
      'create post content',
      'edit any post content',
      'edit own post content',
      'view own unpublished content',
    ]);
  }

  /**
   * A draft is unpublished, owned by the token's user, and needs no hero.
   */
  public function testCreate(): void {
    $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);
    $other = $this->createUser();

    $result = $this->executeTool('create_draft', [
      'type' => 'post',
      'title' => 'A draft',
      'body' => '<p>Hello</p>',
      'summary' => 'Greets.',
      // Not inputs of the tool: they are ignored.
      'status' => 1,
      'uid' => $other->id(),
    ]);

    $node = Node::load($result['id']);
    $this->assertSame('unpublished', $result['status']);
    $this->assertFalse($node->isPublished());
    $this->assertSame((int) $this->author->id(), (int) $node->getOwnerId());
    $this->assertSame('A draft', $node->label());
    $this->assertSame('<p>Hello</p>', $node->body->value);
    $this->assertSame('Greets.', $node->get('field_summary')->value);
    $this->assertSame('Greets.', $result['summary']);
    $this->assertArrayNotHasKey('field_summary', $result['fields']);
    $this->assertSame('content_authoring', $node->body->format);
    $this->assertTrue($node->get('field_hero_image')->isEmpty());
    $this->assertSame('Created through MCP.', $node->getRevisionLogMessage());
    $this->assertSame((int) $this->author->id(), (int) $node->getRevisionUserId());
  }

  /**
   * Required fields other than the hero image are still required.
   */
  public function testCreateValidates(): void {
    $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);

    $this->expectException(ToolCallException::class);
    $this->expectExceptionMessage('The draft was not saved. body:');
    $this->executeTool('create_draft', ['type' => 'post', 'title' => 'No body']);
  }

  /**
   * A field the content type doesn't have is refused.
   */
  public function testCreateUnknownField(): void {
    $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);

    $this->expectException(ToolCallException::class);
    $this->expectExceptionMessage('A post has no "link".');
    $this->executeTool('create_draft', [
      'type' => 'post',
      'title' => 'A draft',
      'body' => 'Text',
      'link' => 'https://example.com',
    ]);
  }

  /**
   * Updating changes only the given fields, and keeps the draft unpublished.
   */
  public function testUpdate(): void {
    $draft = $this->createPost($this->author, NodeInterface::NOT_PUBLISHED, 'Old');
    $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);

    $result = $this->executeTool('update_draft', ['id' => (int) $draft->id(), 'title' => 'New', 'status' => 1]);

    $node = Node::load($draft->id());
    $this->assertSame('unpublished', $result['status']);
    $this->assertFalse($node->isPublished());
    $this->assertSame('New', $node->label());
    $this->assertSame('Body of Old', $node->body->value);
    $this->assertSame('Updated through MCP.', $node->getRevisionLogMessage());
    $this->assertNotSame($draft->getRevisionId(), $node->getRevisionId());
  }

  /**
   * Published content can't be changed, even the token's user's own.
   */
  public function testUpdateRefusesPublished(): void {
    $node = $this->createPost($this->author, NodeInterface::PUBLISHED, 'Live');
    $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);

    $this->assertUpdateRefused($node, sprintf('Content %d is published.', $node->id()));
  }

  /**
   * A draft scheduled for publishing can't be changed.
   */
  public function testUpdateRefusesScheduled(): void {
    $node = $this->createPost($this->author, NodeInterface::NOT_PUBLISHED, 'Scheduled');
    $node->set('publish_on', \Drupal::time()->getRequestTime() + 3600)->save();
    $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);

    $this->assertUpdateRefused($node, sprintf('Content %d is scheduled to be published.', $node->id()));
  }

  /**
   * Another author's draft can't be changed.
   */
  public function testUpdateRefusesOthersDraft(): void {
    $other = $this->createUser();
    $node = $this->createPost($other, NodeInterface::NOT_PUBLISHED, 'Theirs');
    $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);

    $this->assertUpdateRefused($node, sprintf('No content found for "%d".', $node->id()));
  }

  /**
   * A talk's date sets its Authored on and the date in its alias.
   */
  public function testTalkDate(): void {
    $this->setUpTalks();

    $result = $this->executeTool('create_draft', [
      'type' => 'talk',
      'title' => 'My talk',
      'date' => '2026-09-30',
    ]);
    $this->assertSame('2026-09-30T12:00:00+02:00', $result['created']);
    $this->assertStringEndsWith('/talks/2026-09-30-my-talk', $result['url']);

    // Without a date, an update keeps the one the talk has.
    $result = $this->executeTool('update_draft', ['id' => $result['id'], 'title' => 'Our talk']);
    $this->assertSame('2026-09-30T12:00:00+02:00', $result['created']);
    $this->assertStringEndsWith('/talks/2026-09-30-our-talk', $result['url']);

    $result = $this->executeTool('update_draft', ['id' => $result['id'], 'date' => '2025-01-01']);
    $this->assertSame('2025-01-01T12:00:00+01:00', $result['created']);
    $this->assertStringEndsWith('/talks/2025-01-01-our-talk', $result['url']);
    $this->assertSame('unpublished', $result['status']);
    $this->assertFalse(Node::load($result['id'])->isPublished());
  }

  /**
   * Without a date, a new talk is dated when it is drafted.
   */
  public function testTalkWithoutDate(): void {
    $this->setUpTalks();

    $result = $this->executeTool('create_draft', ['type' => 'talk', 'title' => 'My talk']);

    $created = (int) Node::load($result['id'])->getCreatedTime();
    $this->assertGreaterThanOrEqual(\Drupal::time()->getRequestTime(), $created);
    $this->assertLessThanOrEqual(time(), $created);
    $this->assertStringEndsWith('/talks/' . date('Y-m-d', $created) . '-my-talk', $result['url']);
  }

  /**
   * An invalid date is refused, and nothing is saved.
   */
  #[DataProvider('invalidDates')]
  public function testInvalidTalkDate(string $date): void {
    $this->setUpTalks();

    try {
      $this->executeTool('create_draft', ['type' => 'talk', 'title' => 'My talk', 'date' => $date]);
      $this->fail('create_draft accepted the date.');
    }
    catch (ToolCallException $e) {
      $this->assertSame(sprintf('"%s" is not a valid date. Give "date" as YYYY-MM-DD, such as 2026-09-30.', $date), $e->getMessage());
    }
    $this->assertSame([], Node::loadMultiple());
  }

  /**
   * Dates that don't exist or aren't given as YYYY-MM-DD.
   *
   * @return array<string, array{string}>
   *   The dates.
   */
  public static function invalidDates(): array {
    return [
      'empty' => [''],
      'words' => ['next week'],
      'no such day' => ['2026-02-30'],
      'other order' => ['30-09-2026'],
      'with a time' => ['2026-09-30T23:30:00+02:00'],
    ];
  }

  /**
   * Only a talk takes a date.
   */
  public function testDateOnlyForTalks(): void {
    $draft = $this->createPost($this->author, NodeInterface::NOT_PUBLISHED, 'A post');
    $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);

    $this->expectException(ToolCallException::class);
    $this->expectExceptionMessage('A post has no "date".');
    $this->executeTool('update_draft', ['id' => (int) $draft->id(), 'date' => '2026-09-30']);
  }

  /**
   * Without the mcp:drafts scope the tools aren't available.
   */
  public function testNeedsDraftsScope(): void {
    $account = $this->setCurrentToken(['mcp']);
    $manager = $this->container->get('plugin.manager.mcp_server.tool');

    $this->assertFalse($manager->createInstance('create_draft')->checkAccess($account)->isAllowed());
    $this->assertFalse($manager->createInstance('update_draft')->checkAccess($account)->isAllowed());

    $account = $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);
    $this->assertTrue($manager->createInstance('create_draft')->checkAccess($account)->isAllowed());
    $this->assertTrue($manager->createInstance('update_draft')->checkAccess($account)->isAllowed());
  }

  /**
   * Adds talks with their scopes, aliases and timezone as in config/sync.
   */
  private function setUpTalks(): void {
    $this->enableModules(['path', 'token', 'token_or', 'pathauto']);
    $this->installConfig(['system', 'pathauto']);
    $this->createContentType(['type' => 'talk']);
    $sync = new FileStorage(dirname($this->root) . '/config/sync');
    $this->config('system.date')->setData($sync->read('system.date'))->save();
    PathautoPattern::create($sync->read('pathauto.pattern.conference_talk'))->save();
    foreach (['create_talk', 'edit_talk'] as $scope) {
      Oauth2Scope::create($sync->read("simple_oauth.oauth2_scope.mcp_drafts_$scope"))->save();
    }
    $this->grantPermissions(Role::load(RoleInterface::AUTHENTICATED_ID), [
      'create talk content',
      'edit own talk content',
    ]);
    $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);
  }

  /**
   * Creates a post with a body.
   */
  private function createPost(UserInterface $owner, int $status, string $title): NodeInterface {
    return $this->createNode([
      'type' => 'post',
      'uid' => $owner->id(),
      'status' => $status,
      'title' => $title,
      'body' => ['value' => "Body of $title", 'format' => 'content_authoring'],
    ]);
  }

  /**
   * Asserts that update_draft refuses to change a node.
   */
  private function assertUpdateRefused(NodeInterface $node, string $message): void {
    try {
      $this->executeTool('update_draft', ['id' => (int) $node->id(), 'title' => 'Changed']);
      $this->fail('update_draft changed the node.');
    }
    catch (ToolCallException $e) {
      $this->assertStringContainsString($message, $e->getMessage());
    }
    $this->assertSame($node->label(), Node::load($node->id())->label());
  }

}
