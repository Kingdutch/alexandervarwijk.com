<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Makes the MCP endpoint accept OAuth tokens only.
 *
 * The mcp_server module allows cookie authentication on /mcp, and
 * mcp_server_oauth adds oauth2 to it. A request with a browser session would
 * get all of the user's permissions instead of only those of the token's
 * scopes, so only oauth2 is kept.
 */
final class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    $collection->get('mcp_server.handle')?->setOption('_auth', ['oauth2']);
  }

}
