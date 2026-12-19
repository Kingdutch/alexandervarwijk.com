<?php

declare(strict_types=1);

namespace Drupal\av_contact\Twig;

use Drupal\av_contact\Form\ContactForm;
use Drupal\Core\Form\FormBuilderInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Adds av_contact_form() to Twig, for theme components that show the form.
 */
final class ContactFormExtension extends AbstractExtension {

  public function __construct(
    private readonly FormBuilderInterface $formBuilder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFunctions(): array {
    return [
      new TwigFunction('av_contact_form', fn (): array => $this->formBuilder->getForm(ContactForm::class)),
    ];
  }

}
