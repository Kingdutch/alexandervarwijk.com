<?php

/**
 * @file
 * Post update functions for the av theme.
 */

declare(strict_types=1);

use Drupal\Core\Url;

/**
 * Main menu: removes Home, adds Contact.
 *
 * Talks, Writing and Resources are the views' own menu links, changed in
 * their config: Talks stays first, Posts becomes Writing and Resources moves
 * to the footer menu.
 */
function av_post_update_navigation_talks_writing_contact(): string {
  $storage = \Drupal::entityTypeManager()->getStorage('menu_link_content');

  // Where a link points, as a path. An internal: link keeps the path as
  // written, so /contact stays 'contact' once it's an alias.
  $path = static function (string $uri): string {
    if (str_starts_with($uri, 'internal:')) {
      return trim(substr($uri, strlen('internal:')), '/') ?: '<front>';
    }
    $url = Url::fromUri($uri);
    return $url->isRouted() ? $url->getInternalPath() : $uri;
  };
  $front = [
    '<front>',
    trim((string) \Drupal::config('system.site')->get('page.front'), '/'),
  ];

  $done = [];
  $contact = NULL;
  /** @var \Drupal\menu_link_content\MenuLinkContentInterface $link */
  foreach ($storage->loadByProperties(['menu_name' => 'main']) as $link) {
    $to = $path($link->link->uri);
    $label = sprintf('"%s" (%s)', $link->getTitle(), $link->link->uri);
    if ($link->getTitle() === 'Home' && in_array($to, $front, TRUE)) {
      $link->delete();
      $done[] = "Removed $label from the main menu.";
    }
    elseif ($to === 'contact') {
      $contact = $link;
    }
    else {
      $done[] = "Left $label in the main menu: not a known link.";
    }
  }

  if ($contact === NULL) {
    $contact = $storage->create(['menu_name' => 'main', 'title' => 'Contact', 'link' => ['uri' => 'internal:/contact']]);
    $done[] = 'Added "Contact" (internal:/contact) to the main menu.';
  }
  $contact->set('weight', 2)->set('enabled', TRUE)->save();

  return $done ? implode("\n", $done) : 'The menus were already up to date.';
}
