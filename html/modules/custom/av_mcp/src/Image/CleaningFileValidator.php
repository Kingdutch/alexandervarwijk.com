<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Image;

use Drupal\file\FileInterface;
use Drupal\file\Validation\FileValidatorInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Cleans images before and after they are validated.
 *
 * Every upload is validated before it's stored, whichever form or tool it
 * came through. Validating can also resize the image, so it must be upright
 * by then; and GD then drops the colour profile and adds a comment.
 */
final class CleaningFileValidator implements FileValidatorInterface {

  public function __construct(
    private readonly FileValidatorInterface $inner,
    private readonly ImageCleaner $cleaner,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function validate(FileInterface $file, array $validators): ConstraintViolationListInterface {
    $uri = $file->getFileUri();
    if ($this->cleaner->clean($uri)) {
      $file->setSize(filesize($uri));
    }
    $profile = $this->cleaner->read($uri)?->rgbProfile() ?? '';
    $violations = $this->inner->validate($file, $validators);
    $this->cleaner->clean($uri, $profile);
    return $violations;
  }

}
