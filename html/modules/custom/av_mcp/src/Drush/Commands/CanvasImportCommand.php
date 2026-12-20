<?php

declare(strict_types=1);

namespace Drupal\av_mcp\Drush\Commands;

use Drupal\canvas\Entity\Component;
use Drupal\canvas\Entity\Page;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates an unpublished Canvas page from a canvas_export_page result.
 *
 * Meant for a local copy of the site, to preview a draft from live in a
 * branch's theme, so it refuses to run on Upsun. Images and other entities
 * the export references by id that don't exist here are left empty and
 * listed.
 */
#[AsCommand(
  name: 'av_mcp:canvas-import',
  description: 'Creates an unpublished Canvas page from a canvas_export_page result, on a local copy only.',
)]
final class CanvasImportCommand extends Command {

  use AutowireTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addArgument('file', InputArgument::REQUIRED, 'A JSON file with the result of the canvas_export_page MCP tool.');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = new SymfonyStyle($input, $output);
    if (getenv('PLATFORM_PROJECT') !== FALSE) {
      $io->error('This imports pages into a local copy only, never on Upsun.');
      return self::FAILURE;
    }

    $file = $input->getArgument('file');
    $export = is_readable($file) ? json_decode((string) file_get_contents($file), TRUE) : NULL;
    if (!is_array($export) || !isset($export['title']) || !is_array($export['components'] ?? NULL)) {
      $io->error(sprintf('%s is not a canvas_export_page result.', $file));
      return self::FAILURE;
    }

    $missing = [];
    $values = [
      'title' => $export['title'],
      'description' => $export['description'] ?? NULL,
      'page_variant' => $export['page_variant'] ?? NULL,
      'status' => FALSE,
      'components' => [],
    ];
    if (isset($export['image'])) {
      if ($this->exists('media', $export['image'])) {
        $values['image'] = $export['image'];
      }
      else {
        $missing[] = sprintf('The page image (media %s).', $export['image']);
      }
    }
    $alias = $export['alias'] ?? NULL;
    if ($alias !== NULL && $this->entityTypeManager->getStorage('path_alias')->loadByProperties(['alias' => $alias])) {
      $io->warning(sprintf('%s is already in use here, so the page gets no alias.', $alias));
      $alias = NULL;
    }
    if ($alias !== NULL) {
      $values['path'] = ['alias' => $alias];
    }

    foreach ($export['components'] as $item) {
      $inputs = $item['inputs'] ?? [];
      foreach ($this->referenceProps($item['component_id'], $item['component_version']) as $prop => $target_type) {
        $ids = array_column(isset($inputs[$prop]['target_id']) ? [$inputs[$prop]] : (array) ($inputs[$prop] ?? []), 'target_id');
        $absent = array_filter($ids, fn ($id) => !$this->exists($target_type, $id));
        if ($absent) {
          unset($inputs[$prop]);
          $missing[] = sprintf('%s of %s %s (%s %s).', $prop, $item['component_id'], $item['uuid'], $target_type, implode(', ', $absent));
        }
      }
      $values['components'][] = ['inputs' => $inputs] + $item;
    }

    $page = Page::create($values);
    $errors = [];
    foreach ($page->validate() as $violation) {
      $errors[] = sprintf('%s: %s', $violation->getPropertyPath(), strip_tags((string) $violation->getMessage()));
    }
    if ($errors) {
      $io->error(['The page was not created.', ...$errors]);
      return self::FAILURE;
    }
    $page->save();

    $io->success(sprintf('Created unpublished Canvas page %d, "%s", at %s.', $page->id(), $page->label(), $page->toUrl()->toString()));
    if ($missing) {
      $io->warning(['These don\'t exist here and were left empty:', ...$missing]);
    }
    return self::SUCCESS;
  }

  /**
   * Returns the props of a component version that reference entities.
   *
   * @return array<string, string>
   *   The entity type each prop references, keyed by prop name.
   */
  private function referenceProps(string $component_id, string $version): array {
    $component = Component::load($component_id);
    if (!$component instanceof Component || !in_array($version, $component->getVersions(), TRUE)) {
      // Validation names the unknown component or version.
      return [];
    }
    $props = [];
    foreach ($component->getSettings($version)['prop_field_definitions'] ?? [] as $prop => $definition) {
      if ($definition['field_type'] === 'entity_reference') {
        $props[$prop] = $definition['field_storage_settings']['target_type'];
      }
    }
    return $props;
  }

  /**
   * Whether an entity exists.
   */
  private function exists(string $entity_type, int|string $id): bool {
    return $this->entityTypeManager->getStorage($entity_type)->load($id) !== NULL;
  }

}
