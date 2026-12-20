<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\av_mcp\Drush\Commands\CanvasImportCommand;
use Drupal\av_mcp\Plugin\mcp_server\Tool\CanvasExportPage;
use Drupal\canvas\AutoSave\AutoSaveManager;
use Drupal\canvas\ComponentSource\ComponentSourceManager;
use Drupal\canvas\Entity\Component;
use Drupal\canvas\Entity\Page;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\Tests\mcp_server\Kernel\Traits\StdioSessionTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests canvas_export_page and the import of its result on a local copy.
 */
#[Group('av_mcp')]
#[RunTestsInSeparateProcesses]
final class CanvasExportTest extends McpKernelTestBase {

  use MediaTypeCreationTrait;
  use StdioSessionTrait;

  /**
   * A component with a heading prop and slots.
   */
  private const SECTION = 'sdc.canvas_test_sdc.props-slots';

  /**
   * A component with an optional image prop, a media reference.
   */
  private const IMAGE = 'sdc.canvas_test_sdc.image-optional-without-example';

  /**
   * An image media item.
   */
  private Media $media;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->enableModules([
      'block',
      'canvas',
      'canvas_test_sdc',
      'ckeditor5',
      'editor',
      'link',
      'media',
      'media_library',
      'path',
    ]);
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema(Page::ENTITY_TYPE_ID);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['canvas', 'mcp_server']);
    // The scope as in config/sync.
    Oauth2Scope::create((new FileStorage(dirname($this->root) . '/config/sync'))->read('simple_oauth.oauth2_scope.mcp_canvas_read'))->save();
    $this->createMediaType('image', ['id' => 'image']);
    $this->container->get(ComponentSourceManager::class)->generateComponents();

    // As on the site, so Drush, which runs as anonymous, can save a page
    // that shows an image.
    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $role) {
      $this->grantPermissions(Role::load($role), ['access content', 'view media']);
    }
    $file = File::create(['uri' => 'public://headshot.png']);
    $file->save();
    $this->media = Media::create([
      'bundle' => 'image',
      'name' => 'Headshot',
      'field_media_image' => [['target_id' => $file->id(), 'alt' => 'Headshot']],
    ]);
    $this->media->save();

    $this->author = $this->createUser([
      'access content',
      'access mcp server',
      'edit canvas_page',
      CanvasExportPage::PERMISSION,
    ]);
  }

  /**
   * Only a token with mcp:canvas_read is offered the tool.
   */
  public function testScope(): void {
    // Under an umbrella every token holding the umbrella would gain it.
    $scope = Oauth2Scope::load('mcp_canvas_read');
    $this->assertNull($scope->getParent());
    $this->assertFalse($scope->isUmbrella());

    $page = $this->createPage([]);
    $list_and_call = [
      ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
      [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => ['name' => 'canvas_export_page', 'arguments' => ['id' => (int) $page->id()]],
      ],
    ];

    $responses = $this->runStdioSession($this->setCurrentToken(['mcp', 'mcp:drafts']), $list_and_call);
    $this->assertNotContains('canvas_export_page', array_column($responses[2]['result']['tools'], 'name'));
    $this->assertStringContainsString('Tool not found', $responses[3]['error']['message']);

    $responses = $this->runStdioSession($this->setCurrentToken(['mcp', 'mcp:canvas_read']), $list_and_call);
    $this->assertContains('canvas_export_page', array_column($responses[2]['result']['tools'], 'name'));
    $this->assertFalse($responses[3]['result']['isError']);
  }

  /**
   * The export is the editor's draft: the auto-save, not the saved page.
   */
  public function testExportsDraft(): void {
    $page = $this->createPage([$this->section('Saved')]);
    $this->setCurrentToken(['mcp:canvas_read']);
    $export = $this->executeTool('canvas_export_page', ['id' => $page->id()]);
    $this->assertFalse($export['draft']);
    $this->assertSame('Saved', $export['components'][0]['inputs']['heading']);

    $draft = clone $page;
    $draft->set('title', 'Draft title');
    $draft->setComponentTree([$this->section('Draft')]);
    $this->container->get(AutoSaveManager::class)->saveEntity($draft);

    $export = $this->executeTool('canvas_export_page', ['id' => $page->id()]);
    $this->assertTrue($export['draft']);
    $this->assertSame('Draft title', $export['title']);
    $this->assertSame('unpublished', $export['status']);
    $this->assertSame('/landing', $export['alias']);
    $this->assertSame([
      'uuid' => 'a0000000-0000-4000-8000-000000000001',
      'component_id' => self::SECTION,
      'component_version' => $this->version(self::SECTION),
      'parent_uuid' => NULL,
      'slot' => NULL,
      'label' => NULL,
      'inputs' => ['heading' => 'Draft'],
    ], $export['components'][0]);
    // The saved page is unchanged.
    $this->assertSame('Saved', Page::load($page->id())->getComponentTree()->getComponentTreeItemByUuid('a0000000-0000-4000-8000-000000000001')->getInputs()['heading']);
  }

  /**
   * An import rebuilds the exported page as a new unpublished page.
   */
  public function testImportRoundTrip(): void {
    $page = $this->createPage([
      $this->section('Hello'),
      [
        'uuid' => 'a0000000-0000-4000-8000-000000000002',
        'component_id' => self::IMAGE,
        'component_version' => $this->version(self::IMAGE),
        'parent_uuid' => 'a0000000-0000-4000-8000-000000000001',
        'slot' => 'the_body',
        'inputs' => ['image' => ['target_id' => $this->media->id()]],
      ],
    ], ['image' => $this->media->id(), 'description' => 'About me.']);
    $this->setCurrentToken(['mcp:canvas_read']);
    $export = $this->executeTool('canvas_export_page', ['id' => $page->id()]);
    $this->assertSame((int) $this->media->id(), $export['image']);
    $this->assertSame('the_body', $export['components'][1]['slot']);

    // Into another site, where the alias is free.
    $page->delete();
    [$status, $output] = $this->import($export);
    $this->assertSame(Command::SUCCESS, $status, $output);
    $this->assertStringNotContainsString('left empty', $output);
    $import = $this->executeTool('canvas_export_page', ['id' => $this->lastPageId()]);
    $this->assertNotSame($export['id'], $import['id']);
    $this->assertNotSame($export['uuid'], $import['uuid']);
    $this->assertFalse(Page::load($import['id'])->isPublished());
    $this->assertSame(
      array_diff_key($export, ['id' => TRUE, 'uuid' => TRUE]),
      array_diff_key($import, ['id' => TRUE, 'uuid' => TRUE]),
    );

    // Where the alias is taken and the media item doesn't exist.
    $this->media->delete();
    [$status, $output] = $this->import($export);
    $this->assertSame(Command::SUCCESS, $status, $output);
    $this->assertStringContainsString('/landing is already in use here', $output);
    $this->assertStringContainsString('The page image (media ' . $export['image'] . ')', $output);
    $this->assertStringContainsString('image of ' . self::IMAGE . ' a0000000-0000-4000-8000-000000000002', $output);
    $import = $this->executeTool('canvas_export_page', ['id' => $this->lastPageId()]);
    $this->assertNull($import['alias']);
    $this->assertNull($import['image']);
    $this->assertSame([], $import['components'][1]['inputs']);
    $this->assertSame('Hello', $import['components'][0]['inputs']['heading']);
  }

  /**
   * The import refuses to run on Upsun.
   */
  public function testImportRefusedOnUpsun(): void {
    putenv('PLATFORM_PROJECT=abc');
    try {
      [$status, $output] = $this->import(['title' => 'Landing', 'components' => []]);
    }
    finally {
      putenv('PLATFORM_PROJECT');
    }
    $this->assertSame(Command::FAILURE, $status);
    $this->assertStringContainsString('never on Upsun', $output);
    $this->assertSame([], Page::loadMultiple());
  }

  /**
   * Creates an unpublished page at /landing.
   */
  private function createPage(array $components, array $values = []): Page {
    $page = Page::create($values + [
      'title' => 'Landing',
      'status' => FALSE,
      'path' => ['alias' => '/landing'],
      'components' => $components,
    ]);
    $page->save();
    return $page;
  }

  /**
   * Returns a root section with a heading.
   */
  private function section(string $heading): array {
    return [
      'uuid' => 'a0000000-0000-4000-8000-000000000001',
      'component_id' => self::SECTION,
      'component_version' => $this->version(self::SECTION),
      'inputs' => ['heading' => $heading],
    ];
  }

  /**
   * Returns a component's active version.
   */
  private function version(string $component_id): string {
    return Component::load($component_id)->getActiveVersion();
  }

  /**
   * Runs the import command on an export.
   *
   * @return array{int, string}
   *   The exit status and the output.
   */
  private function import(array $export): array {
    $file = $this->container->get('file_system')->tempnam('temporary://', 'export');
    file_put_contents($file, json_encode($export));
    // Drush runs as anonymous.
    $current_user = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser(new AnonymousUserSession());
    $tester = new CommandTester(CanvasImportCommand::create($this->container));
    $status = $tester->execute(['file' => $file]);
    $this->setCurrentUser($current_user);
    return [$status, preg_replace('/\s+/', ' ', $tester->getDisplay())];
  }

  /**
   * Returns the id of the newest page.
   */
  private function lastPageId(): int {
    $ids = array_keys(Page::loadMultiple());
    return (int) end($ids);
  }

}
