<?php

declare(strict_types=1);

namespace Drupal\av_preview\EventSubscriber;

use Drupal\av_preview\PreviewLinks;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps previews, and the 404s of ended links, out of caches and search.
 *
 * This goes by path, as a request without a link that works has no route.
 */
final class PreviewResponseSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After core's FinishResponseSubscriber, which sets Cache-Control.
    return [KernelEvents::RESPONSE => ['onResponse', -10]];
  }

  /**
   * Sets the headers.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest() || !str_starts_with($event->getRequest()->getPathInfo(), PreviewLinks::PATH)) {
      return;
    }
    $headers = $event->getResponse()->headers;
    $headers->set('Cache-Control', 'no-store, private');
    $headers->set('X-Robots-Tag', 'noindex, nofollow');
    // Other sites must not learn the link from the Referer header.
    $headers->set('Referrer-Policy', 'no-referrer');
  }

}
