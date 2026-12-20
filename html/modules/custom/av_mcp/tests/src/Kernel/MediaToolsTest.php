<?php

declare(strict_types=1);

namespace Drupal\Tests\av_mcp\Kernel;

use Drupal\av_mcp\RemoteImageFetcher;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\av_mcp\EventSubscriber\ResourceMetadataSubscriber;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests media_list and media_upload, with HTTP and DNS mocked.
 */
#[Group('av_mcp')]
#[RunTestsInSeparateProcesses]
final class MediaToolsTest extends McpKernelTestBase {

  /**
   * An allow-listed image URL.
   */
  private const URL = 'https://images.unsplash.com/photo-1500000000000-abc?w=1200';

  /**
   * The responses the mocked HTTP client gives, in order.
   */
  private MockHandler $responses;

  /**
   * The requests the mocked HTTP client received.
   *
   * @var list<array{request: \Psr\Http\Message\RequestInterface, options: array}>
   */
  private array $requests = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    if ($container->hasDefinition(RemoteImageFetcher::class)) {
      $container->getDefinition(RemoteImageFetcher::class)->setClass(TestRemoteImageFetcher::class);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->enableModules(['link', 'media']);
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['av_mcp', 'image', 'media', 'system']);

    // The image media type, its field and the media scopes as in config/sync.
    $sync = new FileStorage(dirname($this->root) . '/config/sync');
    MediaType::create($sync->read('media.type.image'))->save();
    FieldStorageConfig::create($sync->read('field.storage.media.field_media_image'))->save();
    FieldConfig::create($sync->read('field.field.media.image.field_media_image'))->save();
    foreach (['field_media_credit', 'field_media_source'] as $field_name) {
      FieldStorageConfig::create($sync->read("field.storage.media.$field_name"))->save();
      FieldConfig::create($sync->read("field.field.media.image.$field_name"))->save();
    }
    foreach (['mcp_media', 'mcp_media_read'] as $id) {
      Oauth2Scope::create($sync->read("simple_oauth.oauth2_scope.$id"))->save();
    }

    TestRemoteImageFetcher::$addresses = ['images.unsplash.com' => ['151.101.2.208']];
    $this->responses = new MockHandler();
    $stack = HandlerStack::create($this->responses);
    $stack->push(Middleware::history($this->requests));
    $this->container->set('http_client', new Client(['handler' => $stack]));

    // Referencing the new file needs "access content", which every token
    // has from the mcp scope.
    $this->author = $this->createUser([
      'access content',
      'access mcp server',
      'create image media',
      'view media',
    ]);
  }

  /**
   * The list shows id, name, bundle, alt, thumbnail and created, paged.
   */
  public function testList(): void {
    $older = $this->createImage('Portrait', 'Alexander smiling', 1700000000);
    $newer = $this->createImage('Headshot', 'Alexander on stage', 1800000000);
    $unpublished = $this->createImage('Hidden', 'Not shown', 1750000000);
    $unpublished->setUnpublished()->save();
    $this->setCurrentToken(['mcp']);

    $result = $this->executeTool('media_list', ['limit' => 1]);
    $this->assertSame(2, $result['total']);
    $this->assertCount(1, $result['items']);
    $item = $result['items'][0];
    $this->assertSame((int) $newer->id(), $item['id']);
    $this->assertSame('Headshot', $item['name']);
    $this->assertSame('image', $item['bundle']);
    $this->assertSame('Alexander on stage', $item['alt']);
    $this->assertStringContainsString('/styles/thumbnail/', $item['thumbnail_url']);
    $this->assertSame(date(DATE_ATOM, 1800000000), $item['created']);

    $result = $this->executeTool('media_list', ['limit' => 1, 'offset' => 1]);
    $this->assertSame((int) $older->id(), $result['items'][0]['id']);

    $result = $this->executeTool('media_list', ['name' => 'trait']);
    $this->assertSame([(int) $older->id()], array_column($result['items'], 'id'));
  }

  /**
   * The read scope lists media; only mcp:media uploads, by name.
   *
   * The server registers only the tools whose checkAccess() allows the
   * token, so a call to any other fails with "Tool not found".
   */
  public function testScopes(): void {
    // registeredTools() creates every tool, and canvas_export_page needs
    // Canvas's services, as on the site.
    $this->enableModules(['canvas']);
    $this->setCurrentToken(['mcp', 'mcp:drafts']);
    $this->assertContains('media_list', $this->registeredTools());
    $this->assertNotContains('media_upload', $this->registeredTools());

    $this->setCurrentToken(['mcp', ResourceMetadataSubscriber::MEDIA_SCOPE]);
    $this->assertContains('media_upload', $this->registeredTools());

    // mcp:media stands alone, so no umbrella a token already holds grants it.
    $scope = Oauth2Scope::load('mcp_media');
    $this->assertNull($scope->getParent());
    $this->assertFalse($scope->isUmbrella());
  }

  /**
   * An allow-listed image becomes one image media item owned by the token.
   */
  public function testUpload(): void {
    $this->setCurrentToken(['mcp', 'mcp:media']);
    $this->responses->append(new Response(200, ['Content-Type' => 'image/png'], $this->png()));

    $result = $this->executeTool('media_upload', [
      'url' => self::URL,
      'name' => 'Portrait',
      'alt' => 'Alexander smiling',
      'credit' => 'Photo by Jane Doe on Unsplash',
      'source_url' => 'https://unsplash.com/photos/abc',
    ]);

    $media = Media::load($result['id']);
    $this->assertSame('image', $media->bundle());
    $this->assertSame('Portrait', $media->getName());
    $this->assertSame('Photo by Jane Doe on Unsplash', $media->get('field_media_credit')->value);
    $this->assertSame('https://unsplash.com/photos/abc', $media->get('field_media_source')->uri);
    $this->assertSame((int) $this->author->id(), (int) $media->getOwnerId());
    $this->assertSame('Alexander smiling', $media->get('field_media_image')->alt);
    $file = $media->get('field_media_image')->entity;
    $this->assertMatchesRegularExpression('#^public://\d{4}-\d{2}/photo-1500000000000-abc\.png$#', $file->getFileUri());
    $this->assertTrue($file->isPermanent());
    $this->assertSame((int) $this->author->id(), (int) $file->getOwnerId());
    $this->assertSame('Alexander smiling', $result['alt']);
    $this->assertCount(1, Media::loadMultiple());

    // The connection is pinned to the address that was checked.
    $this->assertSame(['images.unsplash.com:443:151.101.2.208'], $this->requests[0]['options']['curl'][CURLOPT_RESOLVE]);
    $this->assertFalse($this->requests[0]['options']['allow_redirects']);
  }

  /**
   * Without a credit or source the fields stay empty; a source must be https.
   */
  public function testCreditOptional(): void {
    $this->setCurrentToken(['mcp', 'mcp:media']);
    foreach (['http://unsplash.com/photos/abc', 'javascript:alert(1)', 'unsplash.com/photos/abc'] as $source_url) {
      try {
        $this->executeTool('media_upload', [
          'url' => self::URL,
          'name' => 'Refused',
          'alt' => 'Alt',
          'source_url' => $source_url,
        ]);
        $this->fail("media_upload accepted the source $source_url.");
      }
      catch (ToolCallException $e) {
        $this->assertStringContainsString('"source_url" must be an https link', $e->getMessage());
      }
    }
    // A refused source fetches nothing.
    $this->assertSame([], $this->requests);

    $this->responses->append(new Response(200, ['Content-Type' => 'image/png'], $this->png()));
    $arguments = ['url' => self::URL, 'name' => 'Plain', 'alt' => 'Alt', 'credit' => ' '];
    $result = $this->executeTool('media_upload', $arguments);
    $media = Media::load($result['id']);
    $this->assertSame('Plain', $media->getName());
    $this->assertTrue($media->get('field_media_credit')->isEmpty());
    $this->assertTrue($media->get('field_media_source')->isEmpty());
  }

  /**
   * An image above the field's maximum resolution is scaled down to fit.
   */
  public function testScaling(): void {
    $this->setCurrentToken(['mcp', 'mcp:media']);
    $this->responses->append(
      new Response(200, ['Content-Type' => 'image/png'], $this->png(3000, 1500)),
      new Response(200, ['Content-Type' => 'image/png'], $this->png(1200, 800)),
    );

    $large = Media::load($this->executeTool('media_upload', ['url' => self::URL, 'name' => 'Large', 'alt' => 'Alt'])['id']);
    $item = $large->get('field_media_image')->first();
    $this->assertSame([2560, 1280], [(int) $item->width, (int) $item->height]);
    $this->assertSame([2560, 1280], array_slice(getimagesize($item->entity->getFileUri()), 0, 2));
    $this->assertSame(filesize($item->entity->getFileUri()), (int) $item->entity->getSize());

    $small = Media::load($this->executeTool('media_upload', ['url' => self::URL, 'name' => 'Small', 'alt' => 'Alt'])['id']);
    $item = $small->get('field_media_image')->first();
    $this->assertSame([1200, 800], [(int) $item->width, (int) $item->height]);
  }

  /**
   * Hosts off the allow-list, IP literals and plain http are refused.
   */
  public function testAllowList(): void {
    $this->setCurrentToken(['mcp', 'mcp:media']);
    foreach ([
      'https://example.com/a.png' => 'Images can only be downloaded from images.unsplash.com, not from "example.com".',
      'https://151.101.2.208/a.png' => 'not from "151.101.2.208"',
      'https://[::1]/a.png' => 'not from "[::1]"',
      'http://images.unsplash.com/a.png' => 'is not an https URL',
      'https://images.unsplash.com:8443/a.png' => 'is not an https URL',
      'https://user@images.unsplash.com/a.png' => 'is not an https URL',
    ] as $url => $message) {
      $this->assertUploadRefused($url, $message);
    }
    $this->assertSame([], $this->requests);
  }

  /**
   * An allow-listed name that resolves to a private address is refused.
   */
  public function testPrivateAddress(): void {
    $this->setCurrentToken(['mcp', 'mcp:media']);
    foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254', '192.168.1.1'] as $address) {
      TestRemoteImageFetcher::$addresses = ['images.unsplash.com' => ['151.101.2.208', $address]];
      $this->assertUploadRefused(self::URL, "resolves to $address, which is not a public address");
    }
    $this->assertSame([], $this->requests);
  }

  /**
   * A redirect is followed only to another allow-listed URL.
   */
  public function testRedirects(): void {
    $this->setCurrentToken(['mcp', 'mcp:media']);
    $this->responses->append(new Response(302, ['Location' => 'https://evil.example/a.png']));
    $this->assertUploadRefused(self::URL, 'not from "evil.example"');
    $this->assertCount(1, $this->requests);

    $this->responses->append(
      new Response(301, ['Location' => '/photo-2.png']),
      new Response(200, ['Content-Type' => 'image/png'], $this->png()),
    );
    $result = $this->executeTool('media_upload', ['url' => self::URL, 'name' => 'Moved', 'alt' => 'Alt']);
    $this->assertSame('https://images.unsplash.com/photo-2.png', (string) $this->requests[2]['request']->getUri());
    $this->assertStringEndsWith('/photo-2.png', Media::load($result['id'])->get('field_media_image')->entity->getFileUri());
  }

  /**
   * Content that isn't an image is refused, whatever its header says.
   */
  public function testNotAnImage(): void {
    $this->setCurrentToken(['mcp', 'mcp:media']);
    $this->responses->append(new Response(200, ['Content-Type' => 'text/html'], '<html></html>'));
    $this->assertUploadRefused(self::URL, 'is not a GIF, JPEG, PNG or WebP image (Content-Type "text/html")');

    $this->responses->append(new Response(200, ['Content-Type' => 'image/png'], '<?php echo 1;'));
    $this->assertUploadRefused(self::URL, 'is not a GIF, JPEG, PNG or WebP image (its content is "text/x-php")');

    $this->responses->append(new Response(200, ['Content-Type' => 'image/svg+xml'], '<svg/>'));
    $this->assertUploadRefused(self::URL, 'Content-Type "image/svg+xml"');
  }

  /**
   * An image larger than the cap is refused, with or without Content-Length.
   */
  public function testSizeCap(): void {
    $this->config('av_mcp.settings')->set('media_upload.max_bytes', 1048576)->save();
    $this->setCurrentToken(['mcp', 'mcp:media']);
    $large = $this->png() . str_repeat("\0", 1048576);

    $headers = ['Content-Type' => 'image/png', 'Content-Length' => (string) strlen($large)];
    $this->responses->append(new Response(200, $headers, $large));
    $this->assertUploadRefused(self::URL, 'is larger than 1 MB');

    // Without a Content-Length, reading stops one byte past the cap.
    $this->responses->append(new Response(200, ['Content-Type' => 'image/png'], $large));
    $this->assertUploadRefused(self::URL, 'is larger than 1 MB');

    $this->assertSame([], File::loadMultiple());
  }

  /**
   * Name and alt text are required.
   */
  public function testRequiredInputs(): void {
    $this->setCurrentToken(['mcp', 'mcp:media']);
    $this->expectException(ToolCallException::class);
    $this->expectExceptionMessage('"alt" is required.');
    $this->executeTool('media_upload', ['url' => self::URL, 'name' => 'No alt', 'alt' => ' ']);
  }

  /**
   * Asserts that media_upload refuses a URL and creates nothing.
   */
  private function assertUploadRefused(string $url, string $message): void {
    try {
      $this->executeTool('media_upload', ['url' => $url, 'name' => 'Refused', 'alt' => 'Alt']);
      $this->fail("media_upload accepted $url.");
    }
    catch (ToolCallException $e) {
      $this->assertStringContainsString($message, $e->getMessage());
    }
    $this->assertSame([], Media::loadMultiple());
  }

  /**
   * Returns the tools the server registers for the current token.
   *
   * @return list<string>
   *   The tool ids.
   */
  private function registeredTools(): array {
    $manager = $this->container->get('plugin.manager.mcp_server.tool');
    $account = $this->container->get('current_user');
    return array_values(array_filter(
      array_keys($manager->getDefinitions()),
      fn (string $id) => $manager->createInstance($id)->checkAccess($account)->isAllowed(),
    ));
  }

  /**
   * Creates an image media item.
   */
  private function createImage(string $name, string $alt, int $created): Media {
    $file = File::create(['uri' => 'public://' . strtolower($name) . '.png']);
    file_put_contents($file->getFileUri(), $this->png());
    $file->setPermanent();
    $file->save();
    $media = Media::create([
      'bundle' => 'image',
      'name' => $name,
      'created' => $created,
      'field_media_image' => ['target_id' => $file->id(), 'alt' => $alt],
    ]);
    $media->save();
    return $media;
  }

  /**
   * Returns a PNG, 4×4 unless sized.
   */
  private function png(int $width = 4, int $height = 4): string {
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);
    return ob_get_clean();
  }

}
