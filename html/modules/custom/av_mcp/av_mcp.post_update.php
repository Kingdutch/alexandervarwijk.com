<?php

/**
 * @file
 * Post update functions for AV MCP.
 */

declare(strict_types=1);

use Drupal\av_mcp\Image\ImageCleaner;
use Drupal\Core\File\FileExists;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\image\ImageDerivativeUtilities;

/**
 * Moves body summaries into a Summary field and makes body plain long text.
 *
 * Drupal 12 removes the text_with_summary field type from core. Posts and
 * talks get a separate field_summary, which receives the summary of every
 * revision. Body then becomes text_long, for nodes and for custom blocks.
 * This runs before config import, which can't change the type of a field
 * that has data.
 */
function av_mcp_post_update_body_summary_field(): string {
  $database = \Drupal::database();
  $schema = $database->schema();
  $config_factory = \Drupal::configFactory();
  $bundles = ['post', 'talk'];

  // The new field, and below the body's new type, as in config/sync, so that
  // config import matches them instead of deleting and recreating them.
  $sync = \Drupal::service('config.storage.sync');
  if (!FieldStorageConfig::loadByName('node', 'field_summary')) {
    FieldStorageConfig::create($sync->read('field.storage.node.field_summary'))->save();
  }
  foreach ($bundles as $bundle) {
    if (!FieldConfig::loadByName('node', $bundle, 'field_summary')) {
      FieldConfig::create($sync->read("field.field.node.$bundle.field_summary"))->save();
    }
  }

  // Copy the summaries of posts and talks, of every revision, without saving
  // the nodes.
  $copied = [];
  foreach (['node__body' => 'node__field_summary', 'node_revision__body' => 'node_revision__field_summary'] as $from => $to) {
    $query = $database->select($from, 'b')
      ->fields('b', ['bundle', 'deleted', 'entity_id', 'revision_id', 'langcode', 'delta'])
      ->condition('b.bundle', $bundles, 'IN')
      ->condition('b.body_summary', '', '<>')
      ->isNotNull('b.body_summary');
    $query->addField('b', 'body_summary', 'field_summary_value');
    $copied[$to] = (int) $query->countQuery()->execute()->fetchField();
    $database->insert($to)->from($query)->execute();
  }

  // Resources and custom blocks hide the summary in their forms, so they get
  // no field. Any summary they hold is kept in the log before it's dropped.
  $logger = \Drupal::logger('av_mcp');
  $dropped = 0;
  foreach (['node_revision__body' => 'node', 'block_content_revision__body' => 'block_content'] as $table => $entity_type) {
    $query = $database->select($table, 'b')
      ->fields('b', ['bundle', 'entity_id', 'revision_id', 'langcode', 'body_summary'])
      ->condition('b.body_summary', '', '<>')
      ->isNotNull('b.body_summary')
      ->orderBy('b.revision_id');
    if ($entity_type === 'node') {
      $query->condition('b.bundle', $bundles, 'NOT IN');
    }
    foreach ($query->execute() as $row) {
      $logger->notice('Dropped the summary of @type @bundle @id, revision @revision (@langcode): @summary', [
        '@type' => $entity_type,
        '@bundle' => $row->bundle,
        '@id' => $row->entity_id,
        '@revision' => $row->revision_id,
        '@langcode' => $row->langcode,
        '@summary' => $row->body_summary,
      ]);
      $dropped++;
    }
  }

  // Switch body to text_long in place: the value and format columns stay,
  // only the summary column goes.
  $key_value = \Drupal::keyValue('entity.storage_schema.sql');
  foreach (['node', 'block_content'] as $entity_type) {
    $names = ["field.storage.$entity_type.body"];
    foreach ($config_factory->listAll("field.field.$entity_type.") as $name) {
      if ($config_factory->get($name)->get('field_name') === 'body') {
        $names[] = $name;
      }
    }
    foreach ($names as $name) {
      $config_factory->getEditable($name)->setData($sync->read($name))->save(TRUE);
    }

    $schema_key = "$entity_type.field_schema_data.body";
    $schema_data = $key_value->get($schema_key);
    foreach ($schema_data as $table => &$table_schema) {
      unset($table_schema['fields']['body_summary']);
      if ($schema->fieldExists($table, 'body_summary')) {
        $schema->dropField($table, 'body_summary');
      }
    }
    unset($table_schema);
    $key_value->set($schema_key, $schema_data);
  }

  \Drupal::entityTypeManager()->clearCachedDefinitions();
  \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
  $repository = \Drupal::service('entity.last_installed_schema.repository');
  foreach (['node', 'block_content'] as $entity_type) {
    $repository->setLastInstalledFieldStorageDefinition(FieldStorageConfig::loadByName($entity_type, 'body'));
  }

  return sprintf(
    'Copied %d summaries of posts and talks (%d revisions) into field_summary. Dropped %d summaries of other content, kept in the log. Body is now plain long text.',
    $copied['node__field_summary'],
    $copied['node_revision__field_summary'],
    $dropped,
  );
}

/**
 * Adds the Credit and Source fields to images, and credits two Unsplash photos.
 *
 * Media 48 and 47 came from Unsplash; their file names name the
 * photographers. This runs before config import, so it creates the fields
 * as in config/sync, which config import then matches instead of deleting
 * and recreating them. A credit that's already set is kept.
 */
function av_mcp_post_update_image_credits(): string {
  $sync = \Drupal::service('config.storage.sync');
  foreach (['field_media_credit', 'field_media_source'] as $field_name) {
    if (!FieldStorageConfig::loadByName('media', $field_name)) {
      FieldStorageConfig::create($sync->read("field.storage.media.$field_name"))->save();
    }
    if (!FieldConfig::loadByName('media', 'image', $field_name)) {
      FieldConfig::create($sync->read("field.field.media.image.$field_name"))->save();
    }
  }

  $credits = [
    48 => ['ralph-hutter', 'Photo by Ralph Hutter on Unsplash'],
    47 => ['andy-hermawan', 'Photo by Andy Hermawan on Unsplash'],
  ];
  $filled = [];
  /** @var \Drupal\media\MediaInterface $media */
  foreach (\Drupal::entityTypeManager()->getStorage('media')->loadMultiple(array_keys($credits)) as $id => $media) {
    [$name, $credit] = $credits[$id];
    // Only the image the credit is for, and only when it has no credit yet.
    if ($media->bundle() !== 'image' || !str_contains($media->getName(), $name) || !$media->get('field_media_credit')->isEmpty()) {
      continue;
    }
    $media->set('field_media_credit', $credit)->save();
    $filled[] = $id;
  }
  return $filled ? 'Credited media ' . implode(', ', $filled) . '.' : 'No media needed a credit.';
}

/**
 * Turns the site's images upright and removes their metadata.
 *
 * Uploads are cleaned as they come in; this does the same for the originals
 * in the public and private files, whether or not Drupal has a record of
 * them. Image styles are left out: GD writes those without metadata.
 */
function av_mcp_post_update_clean_images(): string {
  $cleaner = \Drupal::service(ImageCleaner::class);
  $file_system = \Drupal::service('file_system');
  $file_repository = \Drupal::service('file.repository');
  $media_storage = \Drupal::entityTypeManager()->getStorage('media');

  $cleaned = $turned = 0;
  foreach (['public', 'private'] as $scheme) {
    // The private scheme only exists when a path is set for it.
    if (!\Drupal::service('stream_wrapper_manager')->isValidScheme($scheme) || !is_dir("$scheme://")) {
      continue;
    }
    foreach (array_keys($file_system->scanDirectory("$scheme://", '/\.(jpe?g|png|gif|webp)$/i', ['nomask' => '/^styles$/'])) as $uri) {
      // Skip images that are clean already, or can't be read, which is logged.
      $image = $cleaner->clean($uri);
      if (!$image) {
        continue;
      }
      $cleaned++;
      $file = $file_repository->loadByUri($uri);
      // Saving the file entity updates its size.
      $file?->save();
      if ($image->orientation === 1) {
        continue;
      }

      $turned++;
      if (!$file) {
        \Drupal::service(ImageDerivativeUtilities::class)->pathFlush($uri);
        continue;
      }
      // Moving the file deletes its derivatives, and the new name gives it and
      // them new URLs, so no cache can answer with the sideways ones.
      $file = $file_repository->move($file, $uri, FileExists::Rename);
      /** @var \Drupal\media\MediaInterface $media */
      foreach ($media_storage->loadByProperties(['field_media_image.target_id' => $file->id()]) as $media) {
        foreach (['field_media_image', 'thumbnail'] as $field) {
          // Without a width, the field reads both dimensions from the file.
          $media->get($field)->first()->set('width', NULL);
        }
        $media->save();
      }
    }
  }
  return sprintf('Cleaned %d images, %d of which were turned upright. Any that could not be cleaned are in the log.', $cleaned, $turned);
}
