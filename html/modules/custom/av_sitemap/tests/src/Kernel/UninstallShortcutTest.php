<?php

declare(strict_types=1);

namespace Drupal\Tests\av_sitemap\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Uninstalls Shortcut alongside Simple Sitemap, as Drush's anonymous user.
 *
 * The site has shortcut links, which would block the uninstall.
 */
#[Group('av_sitemap')]
#[RunTestsInSeparateProcesses]
final class UninstallShortcutTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'av_sitemap',
    'link',
    'path_alias',
    'shortcut',
    'simple_sitemap',
    'system',
    'user',
  ];

  /**
   * The post-update deletes the links, then uninstalls Shortcut.
   */
  public function testPostUpdateUninstallsShortcut(): void {
    $this->installEntitySchema('shortcut');
    $this->installSchema('shortcut', ['shortcut_set_users']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('simple_sitemap', ['simple_sitemap', 'simple_sitemap_entity_overrides']);
    $this->installConfig(['shortcut', 'simple_sitemap']);
    $entity_type_manager = $this->container->get('entity_type.manager');
    $this->assertNotNull($entity_type_manager->getStorage('shortcut_set')->load('default'));
    foreach (['Add content' => 'internal:/node/add', 'All content' => 'internal:/admin/content'] as $title => $uri) {
      $entity_type_manager->getStorage('shortcut')->create([
        'shortcut_set' => 'default',
        'title' => $title,
        'link' => ['uri' => $uri],
      ])->save();
    }
    $this->assertTrue($this->container->get('current_user')->isAnonymous());

    $this->container->get('module_handler')->loadInclude('av_sitemap', 'php', 'av_sitemap.post_update');
    $message = av_sitemap_post_update_uninstall_shortcut();

    $this->assertSame('Deleted 2 shortcut links (Add content, All content) and uninstalled Shortcut.', $message);

    $this->assertFalse($this->container->get('module_handler')->moduleExists('shortcut'));
    $this->assertTrue($this->container->get('current_user')->isAnonymous());
  }

}
