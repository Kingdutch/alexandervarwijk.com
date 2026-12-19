<?php

declare(strict_types=1);

namespace Drupal\av_contact\Form;

use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Emails a message to the site owner. Nothing is stored.
 *
 * Spam is kept out without cookies or third parties, so the page that shows
 * the form stays in the page cache. See README.md for the checks.
 */
final class ContactForm extends FormBase {

  private const FLOOD_EVENT = 'av_contact';
  private const FLOOD_LIMIT = 3;
  private const FLOOD_WINDOW = 3600;
  private const MIN_SECONDS = 4;
  private const MAX_LINKS = 2;

  public function __construct(
    protected readonly FloodInterface $flood,
    protected readonly MailManagerInterface $mailManager,
    protected readonly LanguageManagerInterface $languageManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'av_contact_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attributes']['class'][] = 'av-contact-form';
    $form['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Your name'),
      '#required' => TRUE,
      '#maxlength' => 100,
      '#attributes' => ['autocomplete' => 'name'],
    ];
    $form['email'] = [
      '#type' => 'email',
      '#title' => $this->t('Your email'),
      '#required' => TRUE,
      '#attributes' => ['autocomplete' => 'email'],
    ];
    $form['message'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Message'),
      '#required' => TRUE,
      '#rows' => 6,
      '#maxlength' => 5000,
    ];
    // Honeypot: hidden from people and assistive technology, filled in by
    // bots.
    $form['homepage'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Leave this field empty'),
      '#attributes' => ['autocomplete' => 'off', 'tabindex' => '-1'],
      '#wrapper_attributes' => ['class' => ['visually-hidden'], 'aria-hidden' => 'true'],
    ];
    // Seconds the form was open, set by js/contact.js when it is sent.
    $form['elapsed'] = ['#type' => 'hidden', '#default_value' => ''];
    $form['privacy'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Your name, email and message are sent to me by email and not stored on this site. I use them only to reply.'),
    ];
    $form['noscript'] = [
      '#type' => 'html_tag',
      '#tag' => 'noscript',
      '#value' => $this->t('This form needs JavaScript to keep spam out.'),
    ];
    $form['actions'] = [
      '#type' => 'actions',
      'submit' => ['#type' => 'submit', '#value' => $this->t('Send')],
    ];
    $form['#attached']['library'][] = 'av_contact/form';
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->hasAnyErrors()) {
      return;
    }
    // One message for every refusal, so a bot can't tell which check failed.
    $refusal = $this->refusal();
    if ($this->isSpam($form_state)) {
      $this->logger('av_contact')->notice('Refused a contact message as spam.');
      $form_state->setErrorByName('', $refusal);
    }
    elseif (!$this->flood->isAllowed(self::FLOOD_EVENT, self::FLOOD_LIMIT, self::FLOOD_WINDOW)) {
      $this->logger('av_contact')->notice('Refused a contact message: more than @limit in an hour from one address.', ['@limit' => self::FLOOD_LIMIT]);
      $form_state->setErrorByName('', $refusal);
    }
    elseif (!Settings::get('av_contact_recipient')) {
      $this->logger('av_contact')->warning('Refused a contact message: $settings[\'av_contact_recipient\'] is not set.');
      $form_state->setErrorByName('', $refusal);
    }
  }

  /**
   * The calm message for a message that wasn't sent, whatever the reason.
   */
  private function refusal(): TranslatableMarkup {
    return $this->t('Your message could not be sent. Please try again later.');
  }

  /**
   * Runs the spam checks. Add a check (such as ALTCHA) here.
   */
  private function isSpam(FormStateInterface $form_state): bool {
    $elapsed = (string) $form_state->getValue('elapsed');
    return $form_state->getValue('homepage') !== ''
      || !ctype_digit($elapsed)
      || (int) $elapsed < self::MIN_SECONDS
      || preg_match_all('~https?://|www\.~i', $form_state->getValue('message')) > self::MAX_LINKS;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->flood->register(self::FLOOD_EVENT, self::FLOOD_WINDOW);
    $result = $this->mailManager->mail(
      'av_contact',
      'message',
      Settings::get('av_contact_recipient'),
      $this->languageManager->getDefaultLanguage()->getId(),
      [
        'name' => $form_state->getValue('name'),
        'email' => $form_state->getValue('email'),
        'message' => $form_state->getValue('message'),
      ],
      $form_state->getValue('email'),
    );
    if ($result['result']) {
      $this->messenger()->addStatus($this->t('Thank you, your message has been sent.'));
    }
    else {
      $this->messenger()->addError($this->refusal());
      $form_state->setRebuild();
    }
  }

}
