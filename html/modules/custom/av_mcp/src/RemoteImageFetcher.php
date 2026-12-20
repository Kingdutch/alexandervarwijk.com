<?php

declare(strict_types=1);

namespace Drupal\av_mcp;

use Drupal\Core\Config\ConfigFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Mcp\Server\Exception\ToolCallException;

/**
 * Downloads an image from a host on the allow-list in av_mcp.settings.
 *
 * A server-side fetch can be pointed at the site's own network, so every
 * request, redirects included, must be https to an allow-listed host name
 * that resolves only to public addresses. The connection is pinned to the
 * address that was checked, so the name can't resolve elsewhere in between.
 */
class RemoteImageFetcher {

  /**
   * The image types the site's image media accept, by extension.
   */
  public const MIME_TYPES = [
    'image/gif' => 'gif',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
  ];

  /**
   * How many redirects are followed, each checked like the first request.
   */
  private const MAX_REDIRECTS = 3;

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Downloads an image.
   *
   * @return array{data: string, extension: string, url: string}
   *   The image's bytes, its extension, and the URL it came from.
   *
   * @throws \Mcp\Server\Exception\ToolCallException
   *   When the URL isn't allowed, or the response isn't an image within the
   *   size cap.
   */
  public function fetch(string $url): array {
    $settings = $this->configFactory->get('av_mcp.settings')->get('media_upload');
    $max_bytes = (int) $settings['max_bytes'];

    for ($redirects = 0;; $redirects++) {
      $host = $this->checkUrl($url, $settings['allowed_hosts']);
      $address = $this->publicAddress($host);
      try {
        $response = $this->httpClient->request('GET', $url, [
          'allow_redirects' => FALSE,
          'http_errors' => FALSE,
          'stream' => TRUE,
          'connect_timeout' => 10,
          'timeout' => 30,
          'headers' => ['Accept' => implode(', ', array_keys(self::MIME_TYPES))],
          'curl' => [CURLOPT_RESOLVE => ["$host:443:$address"]],
        ]);
      }
      catch (GuzzleException $e) {
        throw new ToolCallException(sprintf('Could not download %s: %s', $url, $e->getMessage()));
      }

      $status = $response->getStatusCode();
      if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
        if ($redirects >= self::MAX_REDIRECTS) {
          throw new ToolCallException(sprintf('%s redirects more than %d times.', $url, self::MAX_REDIRECTS));
        }
        $url = (string) UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($response->getHeaderLine('Location')));
        continue;
      }
      if ($status !== 200) {
        throw new ToolCallException(sprintf('%s answered with HTTP %d.', $url, $status));
      }
      break;
    }

    $declared = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
    if (!isset(self::MIME_TYPES[$declared])) {
      throw new ToolCallException(sprintf('%s is not a GIF, JPEG, PNG or WebP image (Content-Type "%s").', $url, $declared));
    }
    if ((int) $response->getHeaderLine('Content-Length') > $max_bytes) {
      throw new ToolCallException(sprintf('%s is larger than %d MB.', $url, $max_bytes / 1048576));
    }

    // Read one byte past the cap, so a body without a Content-Length that is
    // too large is still refused without reading all of it.
    $body = $response->getBody();
    $data = Utils::copyToString($body, $max_bytes + 1);
    $body->close();
    if (strlen($data) > $max_bytes) {
      throw new ToolCallException(sprintf('%s is larger than %d MB.', $url, $max_bytes / 1048576));
    }

    // The bytes must be the image the header says they are.
    $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
    if (!isset(self::MIME_TYPES[$mime])) {
      throw new ToolCallException(sprintf('%s is not a GIF, JPEG, PNG or WebP image (its content is "%s").', $url, $mime));
    }

    return ['data' => $data, 'extension' => self::MIME_TYPES[$mime], 'url' => $url];
  }

  /**
   * Checks that a URL is https to an allow-listed host, and returns the host.
   *
   * @param string $url
   *   The URL.
   * @param list<string> $allowed_hosts
   *   The host names that may be fetched from.
   */
  private function checkUrl(string $url, array $allowed_hosts): string {
    $parts = parse_url($url);
    $host = strtolower($parts['host'] ?? '');
    if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
      throw new ToolCallException(sprintf('"%s" is not an https URL without a port or login.', $url));
    }
    if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== FALSE || !in_array($host, $allowed_hosts, TRUE)) {
      throw new ToolCallException(sprintf('Images can only be downloaded from %s, not from "%s".', implode(', ', $allowed_hosts), $host));
    }
    return $host;
  }

  /**
   * Resolves a host, and returns an address if all of its addresses are public.
   */
  private function publicAddress(string $host): string {
    $addresses = $this->resolve($host);
    if (!$addresses) {
      throw new ToolCallException(sprintf('Could not resolve %s.', $host));
    }
    foreach ($addresses as $address) {
      if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === FALSE) {
        throw new ToolCallException(sprintf('%s resolves to %s, which is not a public address.', $host, $address));
      }
    }
    return $addresses[0];
  }

  /**
   * Looks up the IPv4 addresses of a host, which the download then uses.
   *
   * @return list<string>
   *   The addresses.
   */
  protected function resolve(string $host): array {
    return gethostbynamel($host) ?: [];
  }

}
