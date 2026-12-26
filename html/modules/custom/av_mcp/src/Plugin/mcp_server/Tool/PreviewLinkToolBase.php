<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Plugin\mcp_server\Tool;

use Drupal\av_preview\PreviewLinks;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shared plumbing for the tools that make, list and revoke preview links.
 *
 * Only the mcp:canvas_share scope gives their permission.
 */
abstract class PreviewLinkToolBase extends ContentToolBase {

  /**
   * Makes, lists and revokes the links.
   */
  protected PreviewLinks $previewLinks;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->previewLinks = $container->get(PreviewLinks::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function checkAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, PreviewLinks::PERMISSION);
  }

}
