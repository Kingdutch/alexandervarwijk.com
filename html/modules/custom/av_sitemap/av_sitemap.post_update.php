<?php

/**
 * @file
 * Post-update functions for AV Sitemap.
 */

declare(strict_types=1);

use Drupal\Core\Session\AnonymousUserSession;

/**
 * Uninstalls Shortcut before the config import does.
 */
function av_sitemap_post_update_uninstall_shortcut(): string {
  // Uninstalling Shortcut deletes its default set, and Simple Sitemap's
  // simple_sitemap_entity_bundle_delete() then runs an access-checked
  // shortcut query. Shortcut's query alter looks up the set shown to the
  // current user, finds none, and throws a TypeError. It skips that lookup
  // for accounts that may administer shortcuts. Drush runs as anonymous and
  // no role on the site has the permission, so the config import can't
  // uninstall Shortcut itself; this runs in updb, before it.
  $account = new class() extends AnonymousUserSession {

    /**
     * {@inheritdoc}
     */
    public function hasPermission(string $permission): bool {
      return $permission === 'administer shortcuts';
    }

  };
  $switcher = \Drupal::service('account_switcher');
  $switcher->switchTo($account);
  try {
    // The shortcut links go with the module: Drupal won't uninstall a module
    // whose content entities still exist.
    $storage = \Drupal::entityTypeManager()->getStorage('shortcut');
    $shortcuts = $storage->loadMultiple();
    $titles = array_map(static fn ($shortcut): string => (string) $shortcut->label(), $shortcuts);
    $storage->delete($shortcuts);
    \Drupal::service('module_installer')->uninstall(['shortcut']);
  }
  finally {
    $switcher->switchBack();
  }
  return $titles === []
    ? 'Uninstalled Shortcut.'
    : sprintf('Deleted %d shortcut links (%s) and uninstalled Shortcut.', count($titles), implode(', ', $titles));
}
