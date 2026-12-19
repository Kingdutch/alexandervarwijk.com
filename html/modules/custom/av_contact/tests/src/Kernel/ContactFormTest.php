<?php

declare(strict_types=1);

namespace Drupal\Tests\av_contact\Kernel;

use Drupal\av_contact\Form\ContactForm;
use Drupal\Core\Form\FormState;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Sends a message, and refuses spam and messages without a recipient.
 */
#[Group('av_contact')]
#[RunTestsInSeparateProcesses]
final class ContactFormTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['av_contact', 'dblog', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('dblog', ['watchdog']);
    $this->config('system.site')->set('mail', 'site@example.com')->save();
    $this->setSetting('av_contact_recipient', 'owner@example.com');
  }

  /**
   * A person's message is mailed to the recipient, replying to the visitor.
   */
  public function testSend(): void {
    $errors = $this->submit(['message' => "Hello <b>there</b>,\nsecond line & more. https://example.com"]);

    $this->assertSame([], $errors);
    $mails = $this->getMails();
    $this->assertCount(1, $mails);
    $this->assertSame('owner@example.com', $mails[0]['to']);
    $this->assertSame('site@example.com', $mails[0]['from']);
    $this->assertSame('visitor@example.com', $mails[0]['reply-to']);
    $this->assertSame('Contact form: Ada', $mails[0]['subject']);
    $this->assertStringContainsString("Name: Ada\nEmail: visitor@example.com", $mails[0]['body']);
    $this->assertStringContainsString("Hello <b>there</b>,\nsecond line & more. https://example.com", $mails[0]['body']);
    $this->assertSame(['Thank you, your message has been sent.'], array_map('strval', $this->container->get('messenger')->messagesByType('status')));
  }

  /**
   * A filled-in honeypot is refused.
   */
  public function testHoneypot(): void {
    $this->assertRefused(['homepage' => 'https://spam.example.com']);
  }

  /**
   * A form sent too soon, or without the time JavaScript sets, is refused.
   */
  public function testMinimumTime(): void {
    $this->assertRefused(['elapsed' => '3']);
    $this->assertRefused(['elapsed' => '']);
    $this->assertRefused(['elapsed' => 'abc']);
    $this->assertRefused(['elapsed' => '-10']);
  }

  /**
   * More than two links in the message are refused.
   */
  public function testLinkLimit(): void {
    $this->assertRefused(['message' => 'https://a.example http://b.example www.c.example']);
    $this->assertSame([], $this->submit(['message' => 'https://a.example and www.b.example']));
  }

  /**
   * After three messages in an hour from one address, the next is refused.
   */
  public function testFlood(): void {
    for ($i = 0; $i < 3; $i++) {
      $this->assertSame([], $this->submit());
    }
    $this->assertRefused([], 3);
  }

  /**
   * Without a recipient the form refuses to send and logs a warning.
   */
  public function testUnsetRecipient(): void {
    $this->setSetting('av_contact_recipient', NULL);
    $this->assertRefused();
    $logged = $this->container->get('database')->select('watchdog')
      ->fields('watchdog', ['severity'])
      ->condition('type', 'av_contact')
      ->execute()
      ->fetchCol();
    $this->assertSame([(string) RfcLogLevel::WARNING], $logged);
  }

  /**
   * Submits the form as a person would, with the given values changed.
   *
   * @return array
   *   The form errors.
   */
  private function submit(array $values = []): array {
    $form_state = (new FormState())->setValues($values + [
      'name' => 'Ada',
      'email' => 'visitor@example.com',
      'message' => 'Hello',
      'homepage' => '',
      'elapsed' => '12',
    ]);
    $this->container->get('form_builder')->submitForm(ContactForm::class, $form_state);
    return array_map('strval', $form_state->getErrors());
  }

  /**
   * Asserts the calm refusal, and that no further mail was sent.
   */
  private function assertRefused(array $values = [], int $mails = 0): void {
    $this->assertSame(['' => 'Your message could not be sent. Please try again later.'], $this->submit($values));
    $this->assertCount($mails, $this->getMails());
  }

}
