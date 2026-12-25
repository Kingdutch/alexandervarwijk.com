<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\av_mcp\SlidesUpload;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\mcp_server\Attribute\Tool;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Gives out an address to which the PDF of a talk's slides can be sent.
 */
#[Tool(
  id: 'media_upload_slides',
  label: new TranslatableMarkup('Upload slides'),
  description: new TranslatableMarkup("Adds the PDF of a talk's slides to the media library of alexandervarwijk.com, from a file on your machine. The PDF isn't an argument: this returns an upload_url, and a curl command that sends the file there. The answer to that request gives the id of the new media item, for the slides input of create_draft and update_draft, or an error. The address is a secret that works once, for ten minutes; after a refused file, ask for a new one. The PDF is a public file as soon as it is uploaded, even while the talk is a draft."),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'name' => [
        'type' => 'string',
        'maxLength' => 255,
        'description' => 'The name of the media item in the library, such as the title of the talk and the event. The file is named after it.',
      ],
    ],
    'required' => ['name'],
  ],
  readOnly: FALSE,
  destructive: FALSE,
  idempotent: FALSE,
  openWorld: FALSE,
)]
final class MediaUploadSlides extends MediaToolBase {

  /**
   * Allows and receives the uploads.
   */
  private SlidesUpload $slidesUpload;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->slidesUpload = $container->get(SlidesUpload::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function checkAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'create ' . SlidesUpload::BUNDLE . ' media');
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    $name = trim((string) ($arguments['name'] ?? ''));
    if ($name === '') {
      throw new ToolCallException('"name" is required.');
    }

    $token = $this->slidesUpload->allow($this->currentUser, $name);
    $url = Url::fromRoute('av_mcp.slides_upload', ['token' => $token], ['absolute' => TRUE])->toString(TRUE)->getGeneratedUrl();
    return [
      'upload_url' => $url,
      'command' => "curl -sS -T slides.pdf '$url'",
      'expires_in_seconds' => SlidesUpload::LIFETIME,
      'max_bytes' => $this->slidesUpload->maxBytes(),
    ];
  }

}
