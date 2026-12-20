<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\av_mcp\RemoteImageFetcher;

/**
 * Resolves host names from a fixed list instead of DNS.
 */
final class TestRemoteImageFetcher extends RemoteImageFetcher {

  /**
   * The addresses of each host name.
   *
   * @var array<string, list<string>>
   */
  public static array $addresses = [];

  /**
   * {@inheritdoc}
   */
  protected function resolve(string $host): array {
    return self::$addresses[$host] ?? [];
  }

}
