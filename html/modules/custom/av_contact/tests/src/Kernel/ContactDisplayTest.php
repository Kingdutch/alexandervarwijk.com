<?php

declare(strict_types=1);

namespace Drupal\Tests\av_contact\Kernel;

use Drupal\av_contact\Plugin\Block\ContactBlock;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Render\HtmlResponse;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shows the form on /contact, as a block and from Twig, without a cookie.
 */
#[Group('av_contact')]
#[RunTestsInSeparateProcesses]
final class ContactDisplayTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['av_contact', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
  }

  /**
   * The /contact page can be kept in the page cache: no session, no max-age.
   *
   * The page cache itself skips command-line requests, so the cache HIT is
   * shown on a served copy instead (see the pull request).
   */
  public function testPageIsCacheable(): void {
    $response = $this->container->get('http_kernel')->handle(Request::create('/contact'));

    $this->assertInstanceOf(HtmlResponse::class, $response);
    $this->assertSame(200, $response->getStatusCode());
    $html = (string) $response->getContent();
    $this->assertStringContainsString('av-contact-form', $html);
    $this->assertStringContainsString('name="homepage"', $html);
    $this->assertStringContainsString('name="elapsed"', $html);
    $this->assertSame([], $response->headers->getCookies());
    $this->assertSame(Cache::PERMANENT, $response->getCacheableMetadata()->getCacheMaxAge());
    $this->assertNotContains('session', $response->getCacheableMetadata()->getCacheContexts());
    $this->assertNull($this->container->get('page_cache_kill_switch')->check($response, Request::create('/contact')));
  }

  /**
   * The block and the Twig function render the form.
   */
  public function testBlockAndTwig(): void {
    $block = $this->container->get('plugin.manager.block')->createInstance('av_contact_form');
    $this->assertInstanceOf(ContactBlock::class, $block);
    $block = $block->build();
    $this->assertStringContainsString('av-contact-form', (string) $this->container->get('renderer')->renderInIsolation($block));

    $twig = ['#type' => 'inline_template', '#template' => '<div class="band">{{ av_contact_form() }}</div>'];
    $this->assertStringContainsString('av-contact-form', (string) $this->container->get('renderer')->renderInIsolation($twig));
  }

}
