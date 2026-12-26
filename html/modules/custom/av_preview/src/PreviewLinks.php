<?php

declare(strict_types=1);

namespace Drupal\av_preview;

use Drupal\canvas\Entity\Page;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;

/**
 * Makes, finds, lists and revokes the secret links to Canvas pages.
 *
 * A link's secret is only in the link. The site stores its hash, which is
 * also the id a link is listed and revoked by: it doesn't open the page. An
 * expired link reads as missing, and core's cron removes it.
 *
 * @phpstan-type PreviewLink array{page: int, label: string, uid: int, mcp: bool, created: int, expires: int}
 */
final class PreviewLinks {

  /**
   * The start of every link's path.
   */
  public const PATH = '/preview/';

  /**
   * The permission to make, list and revoke links.
   */
  public const PERMISSION = 'share canvas_page previews';

  /**
   * How many days a link can last.
   */
  public const DAYS = [1, 7, 30];

  /**
   * How many days a link lasts when nothing else is chosen.
   */
  public const DEFAULT_DAYS = 7;

  public function __construct(
    private readonly KeyValueExpirableFactoryInterface $keyValueFactory,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Makes a link to a page.
   *
   * @param \Drupal\canvas\Entity\Page $page
   *   The page.
   * @param int $days
   *   How long the link lasts, one of self::DAYS.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who makes the link.
   * @param string $label
   *   Whom or what the link is for.
   * @param bool $mcp
   *   Whether the link is made over MCP.
   *
   * @return array{id: string, url: string, expires: int}
   *   The link. This is the only time its URL is available.
   */
  public function create(Page $page, int $days, AccountInterface $account, string $label = '', bool $mcp = FALSE): array {
    if (!in_array($days, self::DAYS, TRUE)) {
      throw new \InvalidArgumentException(sprintf('A preview link lasts %s days.', implode(', ', self::DAYS)));
    }
    $token = Crypt::randomBytesBase64();
    $id = self::id($token);
    $created = $this->time->getRequestTime();
    $lifetime = $days * 86400;
    $this->store()->setWithExpire($id, [
      'page' => (int) $page->id(),
      'label' => $label,
      'uid' => (int) $account->id(),
      'mcp' => $mcp,
      'created' => $created,
      'expires' => $created + $lifetime,
    ], $lifetime);
    return [
      'id' => $id,
      'url' => Url::fromRoute('av_preview.page', ['page' => $token], ['absolute' => TRUE])->toString(TRUE)->getGeneratedUrl(),
      'expires' => $created + $lifetime,
    ];
  }

  /**
   * Returns the id of the page a link's secret opens, or NULL if it has ended.
   */
  public function pageId(string $token): ?int {
    return $this->store()->get(self::id($token))['page'] ?? NULL;
  }

  /**
   * Returns the links that work, newest first, by id.
   *
   * @return array<string, PreviewLink>
   *   The links.
   */
  public function list(?int $page_id = NULL): array {
    $links = $this->store()->getAll();
    if ($page_id !== NULL) {
      $links = array_filter($links, fn (array $link) => $link['page'] === $page_id);
    }
    uasort($links, fn (array $a, array $b) => $b['created'] <=> $a['created']);
    return $links;
  }

  /**
   * Ends a link, and returns whether there was one with this id.
   */
  public function revoke(string $id): bool {
    if (!$this->store()->has($id)) {
      return FALSE;
    }
    $this->store()->delete($id);
    return TRUE;
  }

  /**
   * Returns the id of the link with this secret.
   */
  private static function id(string $token): string {
    return hash('sha256', $token);
  }

  /**
   * The links, by id.
   */
  private function store(): KeyValueStoreExpirableInterface {
    return $this->keyValueFactory->get('av_preview');
  }

}
