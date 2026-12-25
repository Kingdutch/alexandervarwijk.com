<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Image;

/**
 * The bytes of a JPEG, PNG, GIF or WebP image, without its metadata.
 *
 * Parsing copies the parts a browser needs to show the image byte for byte and
 * leaves out the rest: EXIF, XMP, IPTC, comments, embedded previews, and
 * anything after the end of the image. The pixels are never decoded.
 */
final class ImageData {

  private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

  /**
   * The optional PNG chunks that change how the image looks.
   */
  private const PNG_COLOR = ['cICP', 'iCCP', 'sRGB', 'gAMA', 'cHRM', 'mDCV', 'cLLI'];
  private const PNG_KEEP = ['tRNS', 'sBIT', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT'];

  /**
   * The application extensions that make a GIF loop, or hold its profile.
   */
  private const GIF_KEEP = ['NETSCAPE2.0', 'ANIMEXTS1.0', 'ICCRGBG1012'];

  /**
   * What comes before the colour profile.
   */
  private string $head = '';

  /**
   * The colour profile, as stored in this type of file. Not split out of GIFs.
   */
  private string $profile = '';

  /**
   * What comes after the colour profile.
   */
  private string $body = '';

  /**
   * The EXIF orientation, from 1 (upright) to 8.
   */
  public private(set) int $orientation = 1;

  /**
   * Parses an image.
   *
   * @param string $data
   *   The file's contents.
   * @param int $type
   *   IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF or IMAGETYPE_WEBP.
   *
   * @throws \UnexpectedValueException
   *   When the file isn't a complete image of that type.
   */
  public function __construct(
    public readonly string $data,
    public readonly int $type,
  ) {
    match ($type) {
      IMAGETYPE_JPEG => $this->parseJpeg(),
      IMAGETYPE_PNG => $this->parsePng(),
      IMAGETYPE_GIF => $this->parseGif(),
      IMAGETYPE_WEBP => $this->parseWebp(),
    };
  }

  /**
   * Returns the image without its metadata.
   */
  public function toString(): string {
    $data = $this->head . $this->profile . $this->body;
    return $this->type === IMAGETYPE_WEBP ? 'RIFF' . pack('V', strlen($data) + 4) . 'WEBP' . $data : $data;
  }

  /**
   * Returns the colour profile if it fits the RGB images that GD writes.
   */
  public function rgbProfile(): string {
    if ($this->type === IMAGETYPE_PNG) {
      // The profile of a PNG is for grey if its colour type is.
      $grey = !(ord($this->head[25]) & 2);
      return $grey && str_contains($this->profile, 'iCCP') ? '' : $this->profile;
    }
    // In a JPEG the profile comes after the marker, the length,
    // "ICC_PROFILE\0", a sequence number and a count; in a WebP after the
    // chunk's name and length.
    $start = $this->type === IMAGETYPE_JPEG ? 18 : 8;
    return substr($this->profile, $start + 16, 4) === 'RGB ' ? $this->profile : '';
  }

  /**
   * Adds a colour profile taken from an image of the same type.
   */
  public function addProfile(string $profile): void {
    if ($profile === '' || $this->profile !== '') {
      return;
    }
    if ($this->type === IMAGETYPE_WEBP) {
      // A profile needs the extended header, which GD only writes for some
      // images.
      if ($this->head === '') {
        [$width, $height] = getimagesizefromstring($this->toString());
        $alpha = str_starts_with($this->body, 'VP8L') && (ord($this->at($this->body, 12, 1)) & 0x10);
        $this->head = 'VP8X' . pack('V', 10) . chr($alpha ? 0x10 : 0) . "\0\0\0"
          . substr(pack('V', $width - 1), 0, 3) . substr(pack('V', $height - 1), 0, 3);
      }
      $this->head[8] = chr(ord($this->head[8]) | 0x20);
    }
    $this->profile = $profile;
  }

  /**
   * Whether the image is an animated PNG or WebP, which GD can't keep.
   */
  public function isAnimated(): bool {
    return match ($this->type) {
      IMAGETYPE_PNG => str_contains($this->body, 'acTL'),
      IMAGETYPE_WEBP => str_contains($this->body, 'ANMF'),
      default => FALSE,
    };
  }

  /**
   * Parses a JPEG: segments up to the end-of-image marker.
   */
  private function parseJpeg(): void {
    $data = $this->data;
    $this->head = $this->at($data, 0, 2);
    $exif_seen = FALSE;
    $pos = 2;
    while (TRUE) {
      if ($this->at($data, $pos, 1) !== "\xFF") {
        throw new \UnexpectedValueException('The JPEG has data where a marker should be.');
      }
      // Any number of FF bytes may come before a marker.
      while ($this->at($data, $pos + 1, 1) === "\xFF") {
        $pos++;
      }
      $marker = ord($data[$pos + 1]);
      if ($marker === 0xD9) {
        $this->body .= "\xFF\xD9";
        return;
      }
      $length = $this->int('n', $data, $pos + 2);
      $payload = $this->at($data, $pos + 4, $length - 2);
      $segment = substr($data, $pos, $length + 2);
      $pos += $length + 2;

      if ($marker === 0xE0 && str_starts_with($payload, "JFIF\0")) {
        $this->head .= $segment;
      }
      elseif ($marker === 0xE2 && str_starts_with($payload, "ICC_PROFILE\0")) {
        $this->profile .= $segment;
      }
      elseif ($marker === 0xE1 && !$exif_seen && str_starts_with($payload, "Exif\0")) {
        $exif_seen = TRUE;
        $this->orientation = $this->readOrientation(substr($payload, 6));
      }
      // The Adobe segment (APP14) says how the colours are encoded. Other
      // application segments and comments are metadata.
      elseif (($marker < 0xE0 || $marker > 0xEF) && $marker !== 0xFE || ($marker === 0xEE && str_starts_with($payload, 'Adobe'))) {
        $this->body .= $segment;
      }

      if ($marker === 0xDA) {
        // Compressed data runs to the next marker that isn't a stuffed FF or
        // a restart marker.
        if (!preg_match('/\xFF+[^\x00\xD0-\xD7\xFF]/', $data, $match, PREG_OFFSET_CAPTURE, $pos)) {
          throw new \UnexpectedValueException('The JPEG has no end.');
        }
        $this->body .= substr($data, $pos, $match[0][1] - $pos);
        $pos = $match[0][1];
      }
    }
  }

  /**
   * Parses a PNG: chunks up to IEND.
   */
  private function parsePng(): void {
    $data = $this->data;
    $this->head = self::PNG_SIGNATURE;
    $pos = strlen(self::PNG_SIGNATURE);
    do {
      $length = $this->int('N', $data, $pos);
      $name = $this->at($data, $pos + 4, 4);
      $chunk = $this->at($data, $pos, $length + 12);
      $pos += $length + 12;
      if ($name === 'IHDR') {
        $this->head .= $chunk;
      }
      elseif (in_array($name, self::PNG_COLOR, TRUE)) {
        $this->profile .= $chunk;
      }
      elseif ($name === 'eXIf') {
        $this->orientation = $this->readOrientation(substr($chunk, 8, $length));
      }
      // An upper case first letter marks the chunks that are the image.
      elseif (ctype_upper($name[0]) || in_array($name, self::PNG_KEEP, TRUE)) {
        $this->body .= $chunk;
      }
    } while ($name !== 'IEND');
  }

  /**
   * Parses a GIF: blocks up to the trailer.
   */
  private function parseGif(): void {
    $data = $this->data;
    $pos = 13 + $this->colorTableSize(ord($this->at($data, 10, 1)));
    $this->head = $this->at($data, 0, $pos);
    while (($block = $this->at($data, $pos, 1)) !== ';') {
      $start = $pos;
      $keep = TRUE;
      if ($block === ',') {
        $pos += 11 + $this->colorTableSize(ord($this->at($data, $pos + 9, 1)));
      }
      elseif ($block === '!') {
        $label = $this->at($data, $pos + 1, 1);
        $keep = $label !== "\xFE" && ($label !== "\xFF" || in_array($this->at($data, $pos + 3, 11), self::GIF_KEEP, TRUE));
        $pos += 2;
      }
      else {
        throw new \UnexpectedValueException('The GIF has an unknown block.');
      }
      // Both end with sub-blocks, each led by its size, up to an empty one.
      while ($size = ord($this->at($data, $pos, 1))) {
        $pos += $size + 1;
      }
      $pos++;
      if ($keep) {
        $this->body .= substr($data, $start, $pos - $start);
      }
    }
    $this->body .= ';';
  }

  /**
   * Returns the size of the colour table that a GIF's flags announce.
   */
  private function colorTableSize(int $flags): int {
    return $flags & 0x80 ? 3 * 2 ** (($flags & 7) + 1) : 0;
  }

  /**
   * Parses a WebP: the chunks of its RIFF container.
   */
  private function parseWebp(): void {
    $data = $this->at($this->data, 0, $this->int('V', $this->data, 4) + 8);
    $pos = 12;
    while ($pos < strlen($data)) {
      $name = $this->at($data, $pos, 4);
      $length = $this->int('V', $data, $pos + 4);
      $chunk = $this->at($data, $pos, $length + 8);
      $pos += $length + 8;
      // Chunks are padded to an even length.
      if ($length % 2) {
        $chunk .= "\0";
        $pos++;
      }
      if ($name === 'VP8X') {
        // Clear the flags that announce EXIF and XMP.
        $chunk[8] = chr(ord($chunk[8]) & ~0x0C);
        $this->head = $chunk;
      }
      elseif ($name === 'ICCP') {
        $this->profile = $chunk;
      }
      elseif ($name === 'EXIF') {
        $exif = substr($chunk, 8);
        $this->orientation = $this->readOrientation(str_starts_with($exif, "Exif\0\0") ? substr($exif, 6) : $exif);
      }
      elseif (in_array($name, ['VP8 ', 'VP8L', 'ALPH', 'ANIM', 'ANMF'], TRUE)) {
        $this->body .= $chunk;
      }
    }
    if ($this->body === '') {
      throw new \UnexpectedValueException('The WebP has no image.');
    }
  }

  /**
   * Reads the orientation from EXIF data; 1 (upright) if it has none.
   */
  private function readOrientation(string $tiff): int {
    [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
    try {
      $pos = $this->int($long, $tiff, 4);
      for ($entries = $this->int($short, $tiff, $pos); $entries > 0; $entries--) {
        if ($this->int($short, $tiff, $pos + 2) === 0x0112) {
          $orientation = $this->int($short, $tiff, $pos + 10);
          return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
        }
        $pos += 12;
      }
    }
    catch (\UnexpectedValueException) {
      // Browsers ignore broken EXIF data too.
    }
    return 1;
  }

  /**
   * Reads an integer in one of unpack()'s formats.
   */
  private function int(string $format, string $data, int $offset): int {
    return unpack($format, $this->at($data, $offset, strtolower($format) === $format ? 2 : 4))[1];
  }

  /**
   * Reads bytes, all of which must be there.
   */
  private function at(string $data, int $offset, int $length): string {
    if ($offset < 0 || $length < 0 || $offset + $length > strlen($data)) {
      throw new \UnexpectedValueException('The image is cut short.');
    }
    return substr($data, $offset, $length);
  }

}
