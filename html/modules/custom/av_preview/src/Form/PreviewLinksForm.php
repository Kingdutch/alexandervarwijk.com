<?php

declare(strict_types=1);

namespace Drupal\av_preview\Form;

use Drupal\av_preview\PreviewLinks;
use Drupal\canvas\Entity\Page;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Lists and revokes preview links: those of one page, or all of them.
 *
 * For one page it also makes them.
 */
final class PreviewLinksForm extends FormBase {

  use AutowireTrait;

  public function __construct(
    protected readonly PreviewLinks $previewLinks,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'av_preview_links';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Page $canvas_page = NULL): array {
    // Links end by themselves, which clears no cache.
    $form['#cache']['max-age'] = 0;

    if ($link = $form_state->get('link')) {
      $form['link'] = [
        '#type' => 'textfield',
        '#title' => $this->t('New preview link'),
        '#description' => $this->t('Copy it now: it is shown only this once. It works until @date.', ['@date' => $this->dateFormatter->format($link['expires'], 'short')]),
        '#value' => $link['url'],
        '#maxlength' => NULL,
        '#size' => 100,
        '#attributes' => ['readonly' => 'readonly'],
      ];
    }

    if ($canvas_page) {
      $form['page'] = ['#type' => 'value', '#value' => $canvas_page];
      $form['create'] = [
        '#type' => 'details',
        '#title' => $this->t('Share %title', ['%title' => $canvas_page->label()]),
        '#description' => $this->t('Anyone who has the link sees the current draft, without an account, until the link expires or you revoke it.'),
        '#open' => TRUE,
      ];
      $form['create']['days'] = [
        '#type' => 'select',
        '#title' => $this->t('Works for'),
        '#options' => array_combine(PreviewLinks::DAYS, array_map(fn (int $days) => $this->formatPlural($days, '1 day', '@count days'), PreviewLinks::DAYS)),
        '#default_value' => PreviewLinks::DEFAULT_DAYS,
      ];
      $form['create']['label'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Label'),
        '#description' => $this->t('Optional: whom or what the link is for. Only shown in the list.'),
        '#maxlength' => 255,
      ];
      $form['create']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Make link'),
        '#button_type' => 'primary',
      ];
    }

    $form['links'] = [
      '#type' => 'table',
      '#header' => [
        ...($canvas_page ? [] : [$this->t('Page')]),
        $this->t('Label'),
        $this->t('Made'),
        $this->t('By'),
        $this->t('Expires'),
        $this->t('Operations'),
      ],
      '#empty' => $this->t('There are no preview links that work.'),
    ];
    $pages = $this->entityTypeManager->getStorage(Page::ENTITY_TYPE_ID);
    $users = $this->entityTypeManager->getStorage('user');
    foreach ($this->previewLinks->list($canvas_page ? (int) $canvas_page->id() : NULL) as $id => $link) {
      $name = $users->load($link['uid'])?->getDisplayName() ?? $this->t('Deleted user');
      $form['links'][$id] = $canvas_page ? [] : [
        'page' => ['#plain_text' => $pages->load($link['page'])?->label() ?? $this->t('Deleted page')],
      ];
      $form['links'][$id] += [
        'label' => ['#plain_text' => $link['label']],
        'created' => ['#plain_text' => $this->dateFormatter->format($link['created'], 'short')],
        'by' => ['#plain_text' => $link['mcp'] ? $this->t('@name, over MCP', ['@name' => $name]) : $name],
        'expires' => ['#plain_text' => $this->dateFormatter->format($link['expires'], 'short')],
        'revoke' => [
          '#type' => 'submit',
          '#value' => $this->t('Revoke'),
          '#name' => "revoke[$id]",
        ],
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // The form is rebuilt instead of redirecting, and its state isn't cached,
    // because either would store a new link with its secret.
    $form_state->setRebuild()->disableCache();

    // This doesn't go by the triggering element: when the link of the pressed
    // button has just ended, its button is gone, and Drupal takes the form's
    // first button to be the one pressed.
    $revoke = $form_state->getUserInput()['revoke'] ?? NULL;
    if ($revoke) {
      $this->previewLinks->revoke((string) key($revoke))
        ? $this->messenger()->addStatus($this->t('The link is revoked and no longer works.'))
        : $this->messenger()->addWarning($this->t('That link had already ended.'));
    }
    elseif ($page = $form_state->getValue('page')) {
      $form_state->set('link', $this->previewLinks->create($page, (int) $form_state->getValue('days'), $this->currentUser(), trim($form_state->getValue('label'))));
    }
    // Start over with an empty label.
    $form_state->setUserInput([]);
  }

}
