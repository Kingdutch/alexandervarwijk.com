<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\av_mcp\ContentSerializer;
use Drupal\Component\Datetime\DateTimePlus;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Mcp\Server\Exception\ToolCallException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shared plumbing for the tools that write unpublished drafts.
 *
 * The tools never publish, delete or change who owns content: they only
 * create unpublished nodes owned by the token's user and change those.
 */
abstract class DraftToolBase extends ContentToolBase {

  /**
   * The text format of the body, the only one the body fields allow.
   */
  private const BODY_FORMAT = 'content_authoring';

  /**
   * The inputs that set fields, shared by create_draft and update_draft.
   */
  protected const FIELD_INPUTS = [
    'title' => [
      'type' => 'string',
      'description' => 'The title.',
    ],
    'body' => [
      'type' => 'string',
      'description' => 'The body (the description, for talks and resources) as HTML: paragraphs, headings, lists, links, code. Required, except for pages, whose content is in their layout.',
    ],
    'summary' => [
      'type' => 'string',
      'description' => 'A short plain-text summary, shown in listings and as the description for search engines. Posts and talks only, required for talks.',
    ],
    'seo_title' => [
      'type' => 'string',
      'description' => 'The title for search engines, if it should differ from the title. Posts and pages only.',
    ],
    'seo_description' => [
      'type' => 'string',
      'description' => 'The description for search engines. Posts and pages only.',
    ],
    'link' => [
      'type' => 'string',
      'description' => 'The URL the resource points to. Resources only, required for them.',
    ],
    'resource_type' => [
      'type' => 'string',
      'description' => 'The name of an existing resource type, such as "Article". Resources only, required for them.',
    ],
    'event' => [
      'type' => 'string',
      'description' => 'The name of the existing event the talk was given at. Talks only, required for them.',
    ],
    'talk_type' => [
      'type' => 'string',
      'description' => 'The name of an existing talk type. Talks only, required for them.',
    ],
    'recording' => [
      'type' => 'integer',
      'description' => 'The id of the media item with the talk\'s recording, a YouTube video, from media_add_youtube or media_list. Talks only.',
    ],
    'slides' => [
      'type' => 'integer',
      'description' => 'The id of the media item with the talk\'s slides, a PDF, from media_upload_slides or media_list. Talks only.',
    ],
    'presenter_notes' => [
      'type' => 'string',
      'description' => 'Notes for the presenter. Talks only.',
    ],
    'date' => [
      'type' => 'string',
      'description' => 'The date the talk was or will be given, as YYYY-MM-DD in the site\'s timezone (Europe/Amsterdam). It sets "Authored on" and the date in the URL. Without it, a new talk is dated today. Talks only.',
    ],
  ];

  /**
   * The field each simple input sets.
   */
  private const FIELDS = [
    'summary' => ContentSerializer::SUMMARY_FIELD,
    'seo_title' => 'field_seo_title',
    'seo_description' => 'field_seo_description',
    'link' => 'field_link',
    'presenter_notes' => 'field_presenter_notes',
  ];

  /**
   * The field and vocabulary each term input sets.
   */
  private const TERM_FIELDS = [
    'resource_type' => ['field_resource_type', 'resource_type'],
    'event' => ['field_talk_event', 'talk_event'],
    'talk_type' => ['field_talk_type', 'talk_types'],
  ];

  /**
   * The field and media type each media input sets.
   */
  private const MEDIA_FIELDS = [
    'recording' => ['field_recording', 'youtube_video'],
    'slides' => ['field_slides', 'slides_pdf'],
  ];

  /**
   * A post's hero image, which the author adds before publishing.
   */
  private const HERO_IMAGE = 'field_hero_image';

  /**
   * The time service.
   */
  private TimeInterface $time;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->time = $container->get('datetime.time');
    return $instance;
  }

  /**
   * The permissions of which the tool needs at least one.
   *
   * @return list<string>
   *   The permission names.
   */
  abstract protected function permissions(): array;

  /**
   * {@inheritdoc}
   */
  public function checkAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermissions($account, $this->permissions(), 'OR');
  }

  /**
   * Sets the fields given in the tool's arguments.
   */
  protected function applyInputs(NodeInterface $node, array $arguments): void {
    if (isset($arguments['title'])) {
      $node->setTitle($arguments['title']);
    }
    if (isset($arguments['body'])) {
      $this->field($node, 'body', 'body')->setValue([
        'value' => $arguments['body'],
        'format' => self::BODY_FORMAT,
      ]);
    }
    foreach (self::FIELDS as $input => $field_name) {
      if (isset($arguments[$input])) {
        $this->field($node, $field_name, $input)->setValue($arguments[$input]);
      }
    }
    foreach (self::MEDIA_FIELDS as $input => [$field_name, $bundle]) {
      if (isset($arguments[$input])) {
        $this->field($node, $field_name, $input)->setValue($this->mediaId($bundle, $arguments[$input], $input));
      }
    }
    foreach (self::TERM_FIELDS as $input => [$field_name, $vocabulary]) {
      if (isset($arguments[$input])) {
        $this->field($node, $field_name, $input)->setValue($this->termId($vocabulary, $arguments[$input], $input));
      }
    }
    if (isset($arguments['date'])) {
      if ($node->bundle() !== 'talk') {
        throw new ToolCallException(sprintf('A %s has no "date".', $node->bundle()));
      }
      $node->setCreatedTime($this->timestamp($arguments['date']));
    }
  }

  /**
   * Validates and saves a draft as a new revision.
   */
  protected function saveDraft(NodeInterface $node, string $log_message): void {
    $node->setUnpublished();
    $node->setNewRevision();
    $node->setRevisionUserId($this->currentUser->id());
    $node->setRevisionCreationTime($this->time->getRequestTime());
    $node->setRevisionLogMessage($log_message);

    $errors = [];
    foreach ($node->validate() as $violation) {
      // The author adds a post's hero image before publishing.
      if ($violation->getPropertyPath() === self::HERO_IMAGE && $node->get(self::HERO_IMAGE)->isEmpty()) {
        continue;
      }
      $errors[] = sprintf('%s: %s', $violation->getPropertyPath() ?: 'content', strip_tags((string) $violation->getMessage()));
    }
    if ($errors) {
      throw new ToolCallException('The draft was not saved. ' . implode(' ', $errors));
    }
    $node->save();
  }

  /**
   * Returns the field an input sets, if the content type has it.
   */
  private function field(NodeInterface $node, string $field_name, string $input): FieldItemListInterface {
    if (!$node->hasField($field_name)) {
      throw new ToolCallException(sprintf('A %s has no "%s".', $node->bundle(), $input));
    }
    return $node->get($field_name);
  }

  /**
   * Turns a date into a timestamp at noon in the site's timezone.
   */
  private function timestamp(string $date): int {
    try {
      return DateTimePlus::createFromFormat('Y-m-d H:i', "$date 12:00")->getTimestamp();
    }
    catch (\InvalidArgumentException | \UnexpectedValueException) {
      throw new ToolCallException(sprintf('"%s" is not a valid date. Give "date" as YYYY-MM-DD, such as 2026-09-30.', $date));
    }
  }

  /**
   * Looks up an existing taxonomy term by name.
   */
  private function termId(string $vocabulary, string $name, string $input): int {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $terms = $storage->loadByProperties(['vid' => $vocabulary, 'name' => $name]);
    if ($terms) {
      return (int) reset($terms)->id();
    }
    $names = array_map(
      fn ($term) => $term->label(),
      $storage->loadByProperties(['vid' => $vocabulary]),
    );
    sort($names);
    throw new ToolCallException(sprintf('No %s named "%s". Use one of: %s.', $input, $name, implode(', ', $names) ?: 'none exist yet'));
  }

  /**
   * Checks that a media item exists and has the type an input takes.
   */
  private function mediaId(string $bundle, int|string $id, string $input): int {
    $media = $this->entityTypeManager->getStorage('media')->load($id);
    if (!$media instanceof MediaInterface || !$media->access('view', $this->currentUser)) {
      throw new ToolCallException(sprintf('No media item found for "%s" with id "%s".', $input, $id));
    }
    if ($media->bundle() !== $bundle) {
      throw new ToolCallException(sprintf('"%s" takes a media item of type "%s", and media item %s is of type "%s".', $input, $bundle, $id, $media->bundle()));
    }
    return (int) $media->id();
  }

}
