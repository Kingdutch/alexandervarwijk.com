<?php

declare(strict_types=1);

namespace Drupal\av_mcp\EventSubscriber;

use Drupal\simple_oauth_server_metadata\Event\ResourceMetadataEvent;
use Drupal\simple_oauth_server_metadata\Event\ResourceMetadataEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Advertises the OAuth scopes that MCP clients request.
 *
 * MCP clients pick the scope to request from the protected resource metadata.
 * mcp_server_oauth only lists the scopes of Tool API bridge tools (the Canvas
 * scopes), so without this clients don't request the scopes of av_mcp's own
 * tools.
 */
final class ResourceMetadataSubscriber implements EventSubscriberInterface {

  /**
   * The simple_oauth.oauth2_scope names clients request.
   *
   * "mcp" reads content. "mcp:drafts" writes drafts: it is a separate
   * umbrella, not a child of "mcp", so tokens granted only "mcp" stay
   * read-only and the consent screen lists writing as its own line.
   * "mcp:canvas_read" reads Canvas drafts through canvas_export_page: a
   * scope of its own, as the bridged Canvas tools' scopes are. So is
   * "mcp:canvas_share", which makes, lists and revokes preview links.
   */
  public const SCOPES = ['mcp', 'mcp:drafts', 'mcp:canvas_read', 'mcp:canvas_share'];

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      ResourceMetadataEvents::BUILD => 'onBuild',
    ];
  }

  /**
   * The scope of the tools that add media, which clients request with SCOPES.
   *
   * An umbrella of its own, not a child of "mcp", so that a token gains the
   * right to add media only when it was granted this scope by name.
   */
  public const MEDIA_SCOPE = 'mcp:media';

  /**
   * Adds the MCP scopes to the supported scopes.
   */
  public function onBuild(ResourceMetadataEvent $event): void {
    $scopes = $event->metadata['scopes_supported'] ?? [];
    $scopes = [...$scopes, ...self::SCOPES, self::MEDIA_SCOPE];
    $event->addMetadataField('scopes_supported', array_values(array_unique($scopes)));
  }

}
