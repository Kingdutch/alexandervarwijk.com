<?php

declare(strict_types=1);

namespace Drupal\Tests\av_sitemap\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Uninstalls Shortcut alongside Simple Sitemap, as Drush's anonymous user.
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
   * The post-update uninstalls Shortcut without the sitemap hook failing.
   */
  public function testPostUpdateUninstallsShortcut(): void {
    $this->installEntitySchema('shortcut');
    $this->installSchema('shortcut', ['shortcut_set_users']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('simple_sitemap', ['simple_sitemap']);
    $this->installConfig(['shortcut', 'simple_sitemap']);
    $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('shortcut_set')->load('default'));
    $this->assertTrue($this->container->get('current_user')->isAnonymous());

    $this->container->get('module_handler')->loadInclude('av_sitemap', 'php', 'av_sitemap.post_update');
    av_sitemap_post_update_uninstall_shortcut();

    $this->assertFalse($this->container->get('module_handler')->moduleExists('shortcut'));
    $this->assertTrue($this->container->get('current_user')->isAnonymous());
  }

}
