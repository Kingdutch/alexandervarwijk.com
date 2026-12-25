<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Controller;

use Drupal\av_mcp\SlidesUpload;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The addresses that media_upload_slides gives out.
 */
final class SlidesUploadController implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(
    private readonly SlidesUpload $slidesUpload,
  ) {}

  /**
   * Turns the PDF in the request's body into a media item.
   */
  public function upload(Request $request, string $token): JsonResponse {
    $length = $request->headers->get('Content-Length');
    try {
      $media = $this->slidesUpload->receive($token, $request->getContent(TRUE), $length === NULL ? NULL : (int) $length);
    }
    catch (HttpExceptionInterface $e) {
      return new JsonResponse(['error' => $e->getMessage()], $e->getStatusCode());
    }
    return new JsonResponse([
      'id' => (int) $media->id(),
      'name' => $media->getName(),
      'bundle' => $media->bundle(),
    ], 201);
  }

}
