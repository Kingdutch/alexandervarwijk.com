<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Media library hooks.
 */
final class MediaLibraryHooks {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_form_FORM_ID_alter() for the media library's upload form.
   *
   * Core checks an image field's resolution, and scales large images down, in
   * the field's own widget only, so not for uploads in the media library.
   */
  #[Hook('form_media_library_add_form_upload_alter')]
  public function limitResolution(array &$form, FormStateInterface $form_state): void {
    if (!isset($form['container']['upload'])) {
      return;
    }
    /** @var \Drupal\media\MediaTypeInterface $media_type */
    $media_type = $this->entityTypeManager->getStorage('media_type')->load($form_state->get('media_library_state')->getSelectedTypeId());
    $settings = $media_type->getSource()->getSourceFieldDefinition($media_type)->getSettings();
    if (!empty($settings['max_resolution']) || !empty($settings['min_resolution'])) {
      $form['container']['upload']['#upload_validators']['FileImageDimensions'] = [
        'maxDimensions' => $settings['max_resolution'],
        'minDimensions' => $settings['min_resolution'],
      ];
    }
  }

}
