<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;

/**
 * Creates a media item for a YouTube video.
 */
#[Tool(
  id: 'media_add_youtube',
  label: new TranslatableMarkup('Add YouTube video'),
  description: new TranslatableMarkup("Adds a YouTube video, such as a talk's recording, to the media library of alexandervarwijk.com from its link, and returns the new media item as media_list does. Give its id as the recording input of create_draft or update_draft. The video must be public or unlisted, and allow embedding. Use media_list first to see whether the video is already there."),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'url' => [
        'type' => 'string',
        'description' => 'The https link to one video, for example "https://www.youtube.com/watch?v=…" or "https://youtu.be/…". A start time or playlist in it is dropped.',
      ],
      'name' => [
        'type' => 'string',
        'maxLength' => 255,
        'description' => "The name of the media item in the library. Without it, the video's title on YouTube.",
      ],
    ],
    'required' => ['url'],
  ],
  readOnly: FALSE,
  destructive: FALSE,
  idempotent: FALSE,
  openWorld: TRUE,
)]
final class MediaAddYoutube extends MediaToolBase {

  /**
   * The media type the tool creates.
   */
  private const BUNDLE = 'youtube_video';

  /**
   * {@inheritdoc}
   */
  public function checkAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'create ' . self::BUNDLE . ' media');
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    /** @var \Drupal\media\MediaInterface $media */
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => self::BUNDLE,
      'uid' => $this->currentUser->id(),
      'name' => trim((string) ($arguments['name'] ?? '')),
      'field_media_oembed_video' => 'https://www.youtube.com/watch?v=' . $this->videoId((string) ($arguments['url'] ?? '')),
    ]);
    // Without a name, this is the video's title, if YouTube gives the video.
    $media->setName($media->getName() ?: 'YouTube video');

    // This asks YouTube for the video.
    $errors = [];
    foreach ($media->validate() as $violation) {
      $errors[] = sprintf('%s: %s', $violation->getPropertyPath() ?: 'media', strip_tags((string) $violation->getMessage()));
    }
    if ($errors) {
      throw new ToolCallException('The video was not added. Check that it is public or unlisted, and allows embedding. ' . implode(' ', $errors));
    }

    $media->save();
    return $this->summarize($media);
  }

  /**
   * Returns the id of the video a YouTube link points to.
   */
  private function videoId(string $url): string {
    $parts = parse_url(trim($url)) ?: [];
    $path = $parts['path'] ?? '';
    parse_str($parts['query'] ?? '', $query);
    $id = ($parts['scheme'] ?? '') !== 'https' ? NULL : match (strtolower($parts['host'] ?? '')) {
      'youtu.be' => substr($path, 1),
      'youtube.com', 'www.youtube.com', 'm.youtube.com' => $path === '/watch' ? $query['v'] ?? NULL : preg_replace('#^/(live|shorts|embed)/#', '', $path),
      default => NULL,
    };
    if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{11}$/D', $id)) {
      throw new ToolCallException(sprintf('"%s" is not an https link to a YouTube video.', $url));
    }
    return $id;
  }

}
