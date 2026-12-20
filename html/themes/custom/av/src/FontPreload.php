<?php

declare(strict_types=1);

namespace Drupal\av;

use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * Preloads the design's fonts on pages that show its components.
 *
 * The fonts use font-display: swap, and the browser only asks for a font once
 * it has the CSS and lays out text in it: the first paint uses the fallback
 * font, and the text changes when the font arrives. Preloading the latin
 * subsets starts their download with the CSS instead. The URLs must match the
 * ones in styles/base/fonts.css, or the browser downloads them twice.
 */
final class FontPreload implements TrustedCallbackInterface {

  /**
   * The fonts to preload, relative to the theme.
   */
  private const FONTS = [
    'fonts/archivo/archivo-latin-wdth-normal.woff2',
    'fonts/figtree/figtree-latin-wght-normal.woff2',
  ];

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['preRender'];
  }

  /**
   * Pre-render callback for the 'component' element.
   */
  public static function preRender(array $element): array {
    if (!str_starts_with($element['#component'] ?? '', 'av:')) {
      return $element;
    }
    $theme_path = base_path() . \Drupal::service('extension.list.theme')->getPath('av');
    foreach (self::FONTS as $font) {
      $element['#attached']['html_head_link'][] = [[
        'rel' => 'preload',
        'href' => $theme_path . '/' . $font,
        'as' => 'font',
        'type' => 'font/woff2',
        'crossorigin' => 'anonymous',
      ]];
    }
    return $element;
  }

}
