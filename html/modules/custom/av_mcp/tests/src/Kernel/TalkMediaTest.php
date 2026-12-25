<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\av_mcp\EventSubscriber\ResourceMetadataSubscriber;
use Drupal\av_mcp\SlidesUpload;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Drupal\media\OEmbed\Provider;
use Drupal\media\OEmbed\Resource;
use Drupal\media\OEmbed\ResourceException;
use Drupal\media\OEmbed\ResourceFetcherInterface;
use Drupal\media\OEmbed\UrlResolverInterface;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests adding a talk's recording and slides, with YouTube mocked.
 */
#[Group('av_mcp')]
#[RunTestsInSeparateProcesses]
final class TalkMediaTest extends McpKernelTestBase {

  /**
   * A small PDF.
   */
  private const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";

  /**
   * The scopes of a token that may write drafts and add media.
   */
  private const SCOPES = [...ResourceMetadataSubscriber::SCOPES, ResourceMetadataSubscriber::MEDIA_SCOPE];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->enableModules(['link', 'media']);
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['image', 'media', 'system']);

    // The media types, the talk's fields and the scopes as in config/sync.
    $sync = new FileStorage(dirname($this->root) . '/config/sync');
    MediaType::create($sync->read('media.type.image'))->save();
    foreach (['youtube_video' => 'field_media_oembed_video', 'slides_pdf' => 'field_media_file'] as $bundle => $field_name) {
      MediaType::create($sync->read("media.type.$bundle"))->save();
      FieldStorageConfig::create($sync->read("field.storage.media.$field_name"))->save();
      FieldConfig::create($sync->read("field.field.media.$bundle.$field_name"))->save();
    }
    $this->createContentType(['type' => 'talk']);
    foreach (['field_recording', 'field_slides'] as $field_name) {
      FieldStorageConfig::create($sync->read("field.storage.node.$field_name"))->save();
      FieldConfig::create($sync->read("field.field.node.talk.$field_name"))->save();
    }
    foreach ([
      'mcp_drafts_create_talk',
      'mcp_drafts_edit_talk',
      'mcp_media',
      'mcp_media_create_image',
      'mcp_media_create_slides_pdf',
      'mcp_media_create_youtube_video',
      'mcp_media_read',
    ] as $id) {
      Oauth2Scope::create($sync->read("simple_oauth.oauth2_scope.$id"))->save();
    }

    // YouTube knows one video.
    $youtube = new Provider('YouTube', 'https://www.youtube.com/', [['url' => 'https://www.youtube.com/oembed']]);
    $resolver = $this->createStub(UrlResolverInterface::class);
    $resolver->method('getProviderByUrl')->willReturn($youtube);
    $resolver->method('getResourceUrl')->willReturnArgument(0);
    $this->container->set('media.oembed.url_resolver', $resolver);
    $fetcher = $this->createStub(ResourceFetcherInterface::class);
    $fetcher->method('fetchResource')->willReturnCallback(fn (string $url) => $url === 'https://www.youtube.com/watch?v=abc-DEF_123'
      ? Resource::video('<iframe></iframe>', 200, 113, $youtube, 'The recording')
      : throw new ResourceException('Not found', $url));
    $this->container->set('media.oembed.resource_fetcher', $fetcher);

    $this->author = $this->createUser([
      'access content',
      'access mcp server',
      'create image media',
      'create post content',
      'create slides_pdf media',
      'create talk content',
      'create youtube_video media',
      'delete own slides_pdf media',
      'edit own post content',
      'edit own slides_pdf media',
      'edit own talk content',
      'view media',
      'view own unpublished content',
    ]);
  }

  /**
   * Only a token with mcp:media may add videos and slides.
   */
  public function testScopes(): void {
    $manager = $this->container->get('plugin.manager.mcp_server.tool');
    $tools = ['media_add_youtube', 'media_upload_slides', 'media_upload'];

    $account = $this->setCurrentToken(ResourceMetadataSubscriber::SCOPES);
    foreach ($tools as $id) {
      $this->assertFalse($manager->createInstance($id)->checkAccess($account)->isAllowed(), $id);
    }

    $account = $this->setCurrentToken(self::SCOPES);
    foreach ($tools as $id) {
      $this->assertTrue($manager->createInstance($id)->checkAccess($account)->isAllowed(), $id);
    }
    $this->assertFalse($account->hasPermission('edit own slides_pdf media'));
    $this->assertFalse($account->hasPermission('delete own slides_pdf media'));
  }

  /**
   * A link to a YouTube video becomes a media item owned by the token's user.
   */
  #[DataProvider('youtubeLinks')]
  public function testYoutube(string $url): void {
    $this->setCurrentToken(self::SCOPES);

    $result = $this->executeTool('media_add_youtube', ['url' => $url]);
    $media = Media::load($result['id']);
    $this->assertSame('youtube_video', $media->bundle());
    $this->assertSame('The recording', $media->getName());
    $this->assertSame('https://www.youtube.com/watch?v=abc-DEF_123', $media->get('field_media_oembed_video')->value);
    $this->assertSame((int) $this->author->id(), (int) $media->getOwnerId());

    $result = $this->executeTool('media_add_youtube', ['url' => $url, 'name' => 'My name']);
    $this->assertSame('My name', $result['name']);
  }

  /**
   * The links YouTube gives to a video.
   *
   * @return array<string, array{string}>
   *   The links.
   */
  public static function youtubeLinks(): array {
    return [
      'watch' => ['https://www.youtube.com/watch?list=PL1&v=abc-DEF_123&t=60'],
      'mobile' => ['https://m.youtube.com/watch?v=abc-DEF_123'],
      'short' => ['https://youtu.be/abc-DEF_123?si=xyz'],
      'live' => ['https://youtube.com/live/abc-DEF_123'],
    ];
  }

  /**
   * Any other link, or a video YouTube doesn't give, is refused.
   */
  #[DataProvider('otherLinks')]
  public function testNotYoutube(string $url, string $message = 'is not an https link to a YouTube video.'): void {
    $this->setCurrentToken(self::SCOPES);
    try {
      $this->executeTool('media_add_youtube', ['url' => $url]);
      $this->fail("media_add_youtube accepted $url.");
    }
    catch (ToolCallException $e) {
      $this->assertStringContainsString($message, $e->getMessage());
    }
    $this->assertSame([], Media::loadMultiple());
  }

  /**
   * Links that aren't to an available YouTube video.
   *
   * @return array<string, array{0: string, 1?: string}>
   *   The links, with the error if it isn't the usual one.
   */
  public static function otherLinks(): array {
    return [
      'empty' => [''],
      'http' => ['http://www.youtube.com/watch?v=abc-DEF_123'],
      'other site' => ['https://vimeo.com/watch?v=abc-DEF_123'],
      'lookalike' => ['https://youtube.com.example.com/watch?v=abc-DEF_123'],
      'login' => ['https://youtube.com@example.com/watch?v=abc-DEF_123'],
      'playlist' => ['https://www.youtube.com/playlist?list=PL1'],
      'channel' => ['https://www.youtube.com/@abcdefghij'],
      'array' => ['https://www.youtube.com/watch?v[]=abc-DEF_123'],
      'unavailable' => ['https://youtu.be/00000000000', 'allows embedding. field_media_oembed_video:'],
    ];
  }

  /**
   * A PDF sent to the address becomes media owned by the token's user, once.
   */
  public function testSlides(): void {
    $this->setCurrentToken(self::SCOPES);
    $url = $this->uploadUrl('Résumé of my talk');
    // The request that sends the file isn't logged in.
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());

    $response = $this->send($url, self::PDF);
    $this->assertSame(201, $response->getStatusCode(), $response->getContent());
    $result = json_decode($response->getContent(), TRUE);
    $media = Media::load($result['id']);
    $this->assertSame(['id' => (int) $media->id(), 'name' => 'Résumé of my talk', 'bundle' => 'slides_pdf'], $result);
    $this->assertSame('slides_pdf', $media->bundle());
    $this->assertSame((int) $this->author->id(), (int) $media->getOwnerId());
    $file = File::load($media->get('field_media_file')->target_id);
    $this->assertSame('public://slides/resume-of-my-talk.pdf', $file->getFileUri());
    $this->assertSame(self::PDF, file_get_contents($file->getFileUri()));
    $this->assertSame('application/pdf', $file->getMimeType());
    $this->assertTrue($file->isPermanent());
    $this->assertSame((int) $this->author->id(), (int) $file->getOwnerId());

    $this->assertRefused($url, self::PDF, 403, 'already used');
  }

  /**
   * An unknown or expired address is refused, and so is a blocked user's.
   */
  public function testSlidesAuthorization(): void {
    $this->setCurrentToken(self::SCOPES);
    $database = $this->container->get('database');

    $url = $this->uploadUrl();
    $this->assertRefused(substr($url, 0, -43) . str_repeat('A', 43), self::PDF, 403, 'unknown');
    // Only a hash of the secret is stored.
    $stored = $database->select('key_value_expire', 'k')
      ->fields('k', ['name', 'expire'])
      ->condition('collection', 'av_mcp.slides_upload')
      ->execute()->fetchAllKeyed();
    $this->assertSame([hash('sha256', substr($url, -43))], array_keys($stored));
    $this->assertEqualsWithDelta(time() + SlidesUpload::LIFETIME, (int) reset($stored), 60);

    $database->update('key_value_expire')
      ->fields(['expire' => time() - 3600])
      ->condition('collection', 'av_mcp.slides_upload')
      ->execute();
    $this->assertRefused($url, self::PDF, 403, 'expired');

    $url = $this->uploadUrl();
    $this->author->block()->save();
    $this->assertRefused($url, self::PDF, 403, 'unknown, expired or already used');
  }

  /**
   * A file that isn't a complete PDF within the limit leaves nothing behind.
   */
  public function testSlidesContent(): void {
    $this->config('field.field.media.slides_pdf.field_media_file')->set('settings.max_filesize', '1 MB')->save();
    $this->setCurrentToken(self::SCOPES);

    $php = '<?php echo 1;';
    $this->assertRefused($this->uploadUrl(), $php, 415, 'The file is not a PDF (its content is "text/x-php").');
    $this->assertRefused($this->uploadUrl(), '', 415, 'The file is not a PDF');

    $large = str_pad(self::PDF, 1048577);
    $this->assertRefused($this->uploadUrl(), $large, 413, 'The file is larger than 1 MB.');
    $this->assertRefused($this->uploadUrl(), $large, 413, 'The file is larger than 1 MB.', []);
    $this->assertRefused($this->uploadUrl(), self::PDF, 400, 'The file did not arrive completely.', ['Content-Length' => '1000']);

    // Found only when the media item is validated, with the file in place.
    $this->assertRefused($this->uploadUrl(str_repeat('a', 256)), self::PDF, 422, 'The slides were not added. name');
  }

  /**
   * The draft tools set a talk's recording and slides from media ids.
   */
  public function testDrafts(): void {
    $recording = Media::create([
      'bundle' => 'youtube_video',
      'field_media_oembed_video' => 'https://www.youtube.com/watch?v=abc-DEF_123',
    ]);
    $recording->save();
    $slides = $this->createSlides();
    $this->setCurrentToken(self::SCOPES);

    $result = $this->executeTool('create_draft', [
      'type' => 'talk',
      'title' => 'A talk',
      'recording' => (int) $recording->id(),
    ]);
    $talk = Node::load($result['id']);
    $this->assertSame($recording->id(), $talk->get('field_recording')->target_id);
    $this->assertTrue($talk->get('field_slides')->isEmpty());

    $result = $this->executeTool('update_draft', ['id' => $result['id'], 'slides' => (int) $slides->id()]);
    $talk = Node::load($result['id']);
    $this->assertSame($recording->id(), $talk->get('field_recording')->target_id);
    $this->assertSame($slides->id(), $talk->get('field_slides')->target_id);
    $this->assertFalse($talk->isPublished());
    $this->assertSame($slides->id(), $result['fields']['field_slides']['values'][0]['id']);
  }

  /**
   * The wrong media, or other content than a talk, is refused.
   */
  public function testDraftsRefuse(): void {
    $slides = $this->createSlides();
    $hidden = $this->createSlides();
    $hidden->setUnpublished()->save();
    $this->setCurrentToken(self::SCOPES);

    foreach ([
      ['talk', ['recording' => (int) $slides->id()], "media item {$slides->id()} is of type \"slides_pdf\"."],
      ['talk', ['slides' => 999], 'No media item found for "slides" with id "999".'],
      ['talk', ['slides' => (int) $hidden->id()], 'No media item found for "slides"'],
      ['post', ['slides' => (int) $slides->id()], 'A post has no "slides".'],
      ['post', ['recording' => (int) $slides->id()], 'A post has no "recording".'],
    ] as [$type, $arguments, $message]) {
      $draft = $this->createNode([
        'type' => $type,
        'uid' => $this->author->id(),
        'status' => NodeInterface::NOT_PUBLISHED,
      ]);
      $targets = [
        'create_draft' => ['type' => $type, 'title' => 'New'],
        'update_draft' => ['id' => (int) $draft->id()],
      ];
      foreach ($targets as $tool => $target) {
        try {
          $this->executeTool($tool, $target + $arguments);
          $this->fail("$tool accepted the media.");
        }
        catch (ToolCallException $e) {
          $this->assertStringContainsString($message, $e->getMessage());
        }
      }
      // No draft was created or changed.
      $this->assertSame($draft->id(), (string) max(array_keys(Node::loadMultiple())));
      $this->assertSame((int) $draft->getRevisionId(), (int) Node::load($draft->id())->getRevisionId());
    }
  }

  /**
   * Asks for an upload address as the current token.
   */
  private function uploadUrl(string $name = 'Slides'): string {
    return $this->executeTool('media_upload_slides', ['name' => $name])['upload_url'];
  }

  /**
   * Sends a file as curl -T does, through the site's HTTP kernel.
   *
   * @param string $url
   *   The address.
   * @param string $content
   *   The file's content.
   * @param array<string, string>|null $headers
   *   The headers, by default the right Content-Length.
   */
  private function send(string $url, string $content, ?array $headers = NULL): Response {
    $request = Request::create($url, 'PUT', content: $content);
    $request->headers->replace($headers ?? ['Content-Length' => (string) strlen($content)]);
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Asserts that a file is refused, and that no file or media is left of it.
   *
   * @param string $url
   *   The address.
   * @param string $content
   *   The file's content.
   * @param int $status
   *   The expected HTTP status.
   * @param string $message
   *   A part of the expected error.
   * @param array<string, string>|null $headers
   *   The request's headers, as for send().
   */
  private function assertRefused(string $url, string $content, int $status, string $message, ?array $headers = NULL): void {
    $stored = fn () => [
      array_keys(Media::loadMultiple()),
      array_keys(File::loadMultiple()),
      is_dir('public://slides') ? array_diff(scandir('public://slides'), ['.', '..']) : [],
    ];
    $before = $stored();
    $response = $this->send($url, $content, $headers);
    $this->assertSame($status, $response->getStatusCode(), $response->getContent());
    $this->assertStringContainsString($message, json_decode($response->getContent(), TRUE)['error']);
    $this->assertSame($before, $stored());
  }

  /**
   * Creates slides.
   */
  private function createSlides(): MediaInterface {
    $file = $this->container->get('file.repository')->writeData(self::PDF, 'public://slides.pdf');
    $media = Media::create(['bundle' => 'slides_pdf', 'name' => 'Slides', 'field_media_file' => $file->id()]);
    $media->save();
    return $media;
  }

}
