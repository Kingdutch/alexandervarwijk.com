<?php

declare(strict_types=1);

namespace Drupal\Tests\av_preview\Kernel;

use Drupal\av_preview\Form\PreviewLinksForm;
use Drupal\av_preview\PreviewLinks;
use Drupal\canvas\AutoSave\AutoSaveManager;
use Drupal\canvas\ComponentSource\ComponentSourceManager;
use Drupal\canvas\Entity\Component;
use Drupal\canvas\Entity\Page;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\metatag\Entity\MetatagDefaults;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests what a preview link shows, when it ends, and that it stays secret.
 */
#[Group('av_preview')]
#[RunTestsInSeparateProcesses]
final class PreviewLinksTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * A component with a heading prop.
   */
  private const COMPONENT = 'sdc.canvas_test_sdc.props-slots';

  /**
   * {@inheritdoc}
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'av_preview',
    'block',
    'canvas',
    'canvas_test_sdc',
    'ckeditor5',
    'datetime',
    'editor',
    'field',
    'file',
    'filter',
    'image',
    'link',
    'media',
    'media_library',
    'metatag',
    'metatag_open_graph',
    'options',
    'path',
    'path_alias',
    'simpleanalytics',
    'system',
    'text',
    'token',
    'user',
    'views',
  ];

  /**
   * Simple Analytics has no schema for its settings.
   *
   * @var string[]
   */
  protected static $configSchemaCheckerExclusions = ['simpleanalytics.settings'];

  /**
   * Makes the links.
   */
  private UserInterface $author;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'path_alias', 'file', 'media', Page::ENTITY_TYPE_ID] as $entity_type) {
      $this->installEntitySchema($entity_type);
    }
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['canvas', 'metatag', 'simpleanalytics', 'system', 'user']);
    $this->container->get(ComponentSourceManager::class)->generateComponents();
    // The referrer and addresses as in config/sync.
    $global = MetatagDefaults::load('global');
    $global->set('tags', [
      'referrer' => 'unsafe-url',
      'canonical_url' => '[current-page:url:absolute]',
      'shortlink' => '[current-page:url:unaliased]',
      'og_url' => '[current-page:url:absolute]',
    ] + $global->get('tags'))->save();
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['access content']);
    $this->author = $this->createUser([PreviewLinks::PERMISSION], 'author');
    $this->setCurrentUser(new AnonymousUserSession());
  }

  /**
   * A link shows the draft, or the saved page when there is no draft.
   */
  public function testShowsDraft(): void {
    foreach ([FALSE, TRUE] as $published) {
      $page = $this->createPage($published);
      $link = $this->links()->create($page, 7, $this->author);
      $response = $this->get($link['url']);
      $this->assertSame(200, $response->getStatusCode());
      $this->assertStringContainsString('Saved heading', $response->getContent());

      $this->saveDraft($page);
      $response = $this->get($link['url']);
      $this->assertStringContainsString('Draft heading', $response->getContent());
      $this->assertStringNotContainsString('Saved heading', $response->getContent());
      $this->assertStringContainsString('<title>Draft title |', $response->getContent());
      $this->assertMatchesRegularExpression('/<body[^>]* class="[^"]*canvas-page/', $response->getContent());

      // The page's own address doesn't change, before or after a preview.
      $public = $this->get($page->toUrl()->toString());
      $this->assertSame($published ? 200 : 403, $public->getStatusCode());
      $this->assertStringNotContainsString('Draft', $public->getContent());
      if ($published) {
        $this->assertStringContainsString('Saved heading', $public->getContent());
      }
      $this->assertStringContainsString('Draft heading', $this->get($link['url'])->getContent());
    }
  }

  /**
   * Links that don't work are not found, and no answer may be cached.
   */
  public function testEnds(): void {
    $links = $this->links();
    $page = $this->createPage();
    $this->assertSame(404, $this->get('/preview/unknown')->getStatusCode());

    $revoked = $links->create($page, 7, $this->author);
    $other = $links->create($page, 7, $this->author);
    $this->assertSame(200, $this->get($revoked['url'])->getStatusCode());
    $this->assertTrue($links->revoke($revoked['id']));
    $this->assertFalse($links->revoke($revoked['id']));
    $this->assertSame(404, $this->get($revoked['url'])->getStatusCode());
    $this->assertSame(200, $this->get($other['url'])->getStatusCode());

    $expired = $links->create($page, 1, $this->author);
    $this->assertSame(\Drupal::time()->getRequestTime() + 86400, $expired['expires']);
    $this->assertSame(200, $this->get($expired['url'])->getStatusCode());
    $this->container->get('database')->update('key_value_expire')
      ->fields(['expire' => \Drupal::time()->getRequestTime()])
      ->condition('collection', 'av_preview')
      ->condition('name', $expired['id'])
      ->execute();
    $this->assertSame(404, $this->get($expired['url'])->getStatusCode());
    $this->assertArrayNotHasKey($expired['id'], $links->list());

    $page->delete();
    $this->assertSame(404, $this->get($other['url'])->getStatusCode());
  }

  /**
   * The secret is stored nowhere and sent to no one else.
   */
  public function testStaysSecret(): void {
    $page = $this->createPage(TRUE);
    $link = $this->links()->create($page, 7, $this->author);
    $token = basename($link['url']);
    $this->assertSame([hash('sha256', $token)], array_keys($this->links()->list()));
    $this->get($link['url']);
    $this->assertNotStored($token);

    // Analytics is on elsewhere, so its absence below means something.
    $this->assertStringContainsString('simpleanalytics', $this->get($page->toUrl()->toString())->getContent());
    $not_found = $this->get('/nothing');
    $this->assertStringContainsString('simpleanalytics', $not_found->getContent());
    // The dynamic page cache, which is off in a kernel test, must keep that
    // page apart from the one for a preview link.
    $this->assertContains('url.path', $not_found->getCacheableMetadata()->getCacheContexts());
    // The last one is a link with a full stop pasted along.
    foreach ([$link['url'] => 200, '/preview/unknown' => 404, $link['url'] . '.' => 404] as $url => $status) {
      $response = $this->get($url);
      $this->assertSame($status, $response->getStatusCode());
      $html = $response->getContent();
      $this->assertStringNotContainsString('simpleanalytics', $html);
      $this->assertStringNotContainsString('unsafe-url', $html);
      $this->assertStringContainsString('<meta name="referrer" content="no-referrer"', $html);
      // Such as in the canonical and Open Graph tags.
      $this->assertDoesNotMatchRegularExpression('/<(link|meta)[^>]*preview/', $html);
    }
  }

  /**
   * The form shows a new link once, lists what's there and revokes.
   */
  public function testForm(): void {
    $page = $this->createPage();
    $path = Url::fromRoute('av_preview.page_links', ['canvas_page' => $page->id()])->toString();
    $this->assertSame(403, $this->get($path)->getStatusCode());
    $this->assertSame(403, $this->get('/admin/content/preview-links')->getStatusCode());
    $over_mcp = $this->links()->create($page, 30, $this->author, 'For Jane', TRUE);

    $this->setCurrentUser($this->author);
    $operations = $this->container->get('entity_type.manager')->getListBuilder(Page::ENTITY_TYPE_ID)->getOperations($page);
    $this->assertSame($path, $operations['preview_links']['url']->toString());

    $html = $this->submit($page, ['days' => '1', 'label' => 'For Joe']);
    $this->assertSame(1, preg_match('#http://localhost/preview/([\w-]{43})#', $html, $match));
    $this->assertStringContainsString('For Joe', $html);
    $this->assertNotStored($match[1]);
    $id = hash('sha256', $match[1]);
    $this->assertSame(86400, $this->links()->list()[$id]['expires'] - $this->links()->list()[$id]['created']);
    $this->assertFalse($this->links()->list()[$id]['mcp']);

    // Afterwards the list has both links, but neither address.
    foreach ([$path, '/admin/content/preview-links'] as $list) {
      $html = $this->get($list)->getContent();
      $this->assertStringContainsString('For Joe', $html);
      $this->assertStringContainsString('author, over MCP', $html);
      $this->assertStringNotContainsString($match[1], $html);
      $this->assertStringNotContainsString(basename($over_mcp['url']), $html);
    }

    $this->submit($page, ['revoke' => [$id => 'Revoke']]);
    $this->assertSame([$over_mcp['id']], array_keys($this->links()->list()));
    // A button for a link that has ended makes or revokes no other link.
    $this->submit($page, ['revoke' => [$id => 'Revoke'], 'days' => '7', 'label' => '']);
    $this->submit(NULL, ['revoke' => [$id => 'Revoke']]);
    $this->assertSame([$over_mcp['id']], array_keys($this->links()->list()));
  }

  /**
   * Submits the form as a browser does, and returns the page it answers with.
   */
  private function submit(?Page $page, array $input): string {
    $form_state = (new FormState())
      ->setUserInput($input + [
        'form_id' => 'av_preview_links',
        'form_token' => $this->container->get('csrf_token')->get('form_token_placeholder_' . Crypt::hashBase64('av_preview_links')),
      ])
      ->addBuildInfo('args', $page ? [$page] : []);
    $builder = $this->container->get('form_builder');
    $request = Request::create('/', 'POST');
    $request->setSession($this->container->get('request_stack')->getSession());
    $this->container->get('request_stack')->push($request);
    $form = $builder->buildForm(PreviewLinksForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $html = (string) $this->container->get('renderer')->renderInIsolation($form);
    $this->container->get('request_stack')->pop();
    return $html;
  }

  /**
   * Asserts that a secret is in none of the database's tables.
   */
  private function assertNotStored(string $token): void {
    $database = $this->container->get('database');
    foreach ($database->schema()->findTables('%') as $table) {
      foreach ($database->select($table, 't')->fields('t')->execute()->fetchAll(FetchAs::Associative) as $row) {
        $this->assertStringNotContainsString($token, serialize($row), $table);
      }
    }
  }

  /**
   * Requests an address, and checks a preview's headers.
   */
  private function get(string $url): Response {
    // As a visit of its own: not under the request that a kernel test starts
    // with, nor with the meta tags of the previous visit.
    $request_stack = $this->container->get('request_stack');
    $test_request = $request_stack->pop();
    drupal_static_reset('metatag_attachments');
    $request = Request::create($url);
    $request->setSession($test_request->getSession());
    $response = $this->container->get('http_kernel')->handle($request);
    // The kernel leaves the request behind, as it expects no other.
    while ($request_stack->pop()) {
      continue;
    }
    $request_stack->push($test_request);
    if (str_starts_with(parse_url($url, PHP_URL_PATH), '/preview/')) {
      $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
      $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
      $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
    }
    return $response;
  }

  /**
   * Creates a page with one component.
   */
  private function createPage(bool $published = FALSE): Page {
    $page = Page::create([
      'title' => 'Saved title',
      'status' => $published,
      'components' => [$this->component('Saved heading')],
    ]);
    $page->save();
    return $page;
  }

  /**
   * Changes a page as the Canvas editor does, without publishing.
   */
  private function saveDraft(Page $page): void {
    $draft = clone $page;
    $draft->set('title', 'Draft title');
    $draft->setComponentTree([$this->component('Draft heading')]);
    $this->container->get(AutoSaveManager::class)->saveEntity($draft);
  }

  /**
   * Returns a component with a heading.
   */
  private function component(string $heading): array {
    return [
      'uuid' => 'a0000000-0000-4000-8000-000000000001',
      'component_id' => self::COMPONENT,
      'component_version' => Component::load(self::COMPONENT)->getActiveVersion(),
      'inputs' => ['heading' => $heading],
    ];
  }

  /**
   * Returns the service under test.
   */
  private function links(): PreviewLinks {
    return $this->container->get(PreviewLinks::class);
  }

}
