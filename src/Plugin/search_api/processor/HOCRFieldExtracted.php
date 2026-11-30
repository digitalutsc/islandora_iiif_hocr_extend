<?php

namespace Drupal\islandora_iiif_hocr_extend\Plugin\search_api\processor;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\file\FileInterface;
use Drupal\media\Plugin\media\Source\File;
use Drupal\node\NodeInterface;
use Drupal\search_api\Item\ItemInterface;
use Drupal\search_api\Plugin\PluginFormTrait;
use Drupal\search_api\SearchApiException;
use Drupal\islandora_hocr\Plugin\search_api\processor\HOCRField;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Facilitate indexing of HOCR.
 *
 * @SearchApiProcessor(
 *   id = "islandora_hocr_extracted_field",
 *   label = @Translation("Islandora hOCR Extracted field"),
 *   description = @Translation("Extract and Add hOCR to the index."),
 *   stages = {
 *     "add_properties" = 20,
 *   },
 *   locked = true,
 *   hidden = true,
 * )
 */
class HOCRFieldExtracted extends HOCRField {

  use PluginFormTrait;

  const PROPERTY_NAME = 'islandora_hocr_extracted_field';

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);

    $instance->entityTypeManager = $container->get('entity_type.manager');

    return $instance;
  }

  /**
   * {@inheritDoc}
   */
  public function addFieldValues(ItemInterface $item) {
    try {
      $entity = $item->getOriginalObject()->getValue();
    }
    catch (SearchApiException $e) {
      return;
    }

    if (!($entity instanceof NodeInterface)) {
      return;
    }

    $data = [
      'file' => [
        'value' => NULL,
      ],
      'uri' => [
        'value' => NULL,
      ],
      'content' => [
        'value' => NULL,
      ],
    ];
    $data['file']['callable'] = function () use ($entity, &$data) {
      $data['file']['value'] ??= $this->getFileLite($entity);
      return $data['file']['value'];
    };
    $data['uri']['callable'] = function () use (&$data) {
      $data['uri']['value'] ??= $data['file']['callable']() ? $data['file']['value']->getFileUri() : NULL;
      return $data['uri']['value'];
    };
    $data['content']['callable'] = function () use (&$data, $item) {
      if (!isset($data['content']['value']) && $data['uri']['callable']()) {
        // A file missing on disk (or otherwise unreadable) has no text.
        $content = @file_get_contents($data['uri']['value']);
        if ($content === FALSE) {
          $this->logger->warning('Failed to read hOCR for @item in @uri.', [
            '@item' => $item->getId(),
            '@uri' => $data['uri']['value'],
          ]);
        }
        else {
          $data['content']['value'] = $content;
        }
      }
      return $data['content']['value'];
    };

    $fields = $item->getFields();

    foreach ($data as $key => $info) {
      $spec_fields = $this->getFieldsHelper()
        ->filterForPropertyPath(
          $fields,
          $item->getDatasourceId(),
          static::PROPERTY_NAME . ":$key"
        );
      foreach ($spec_fields as $field) {
        if (!$field->getValues()) {
          // Lazily load content from entity, as the field might already be
          // populated.
          $content = $info['callable']();

          // Null check to only process if content is not NULL.
          if ($content !== NULL) {
            // Strip all tags of xml.
            $cleaned = \strip_tags($content);

            // Decode entities: hOCR escapes &, <, >, " and ' in the text.
            $cleaned = Html::decodeEntities($cleaned);

            // Remove white space and new line after strip_tags.
            $cleaned = preg_replace('/\s+/', ' ', $cleaned);

            // Remove if any "- ", if there is.
            $cleaned = str_replace('- ', '', $cleaned);
            $field->addValue($cleaned);
          }
        }
      }
    }
  }

  /**
   * Find the target file for this node.
   *
   * Islandora Lite objects reference their media in
   * field_islandora_object_media; islandora_hocr's own getFile() looks for
   * media whose field_media_of points at the node instead.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node for which to find a file containing HOCR.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file containing HOCR, or NULL.
   */
  protected function getFileLite(NodeInterface $node) : ?FileInterface {
    if (!$node->hasField('field_islandora_object_media')) {
      return NULL;
    }
    $hocr_media = [];
    // Get all media entities referenced by this node.
    $medias = $node->get('field_islandora_object_media')->referencedEntities();

    // Find all media entities that are hOCR media uses.
    foreach ($medias as $media) {
      // Media without a media use, or whose use has no URI, are not hOCR.
      $use = $media->hasField('field_media_use') ? $media->get('field_media_use')->entity : NULL;
      $uri = $use && $use->hasField('field_external_uri') ? $use->get('field_external_uri')->uri : NULL;
      if ($uri === 'https://discoverygarden.ca/use#hocr') {
        $hocr_media[] = $media;
      }
    }

    $anonymous = new AnonymousUserSession();

    // Go through all the hOCR files and return the first one that is
    // accessible by anonymous users.
    foreach ($hocr_media as $media) {
      if (!$media) {
        continue;
      }
      elseif (!$media->access('view', $anonymous, FALSE)) {
        continue;
      }
      $source = $media->getSource();
      if ($source instanceof File) {
        $fid = $source->getSourceFieldValue($media);
        $file = $this->entityTypeManager->getStorage('file')->load($fid);
        if (!$file || !$file->access('view', $anonymous, FALSE)) {
          continue;
        }
        return $file;
      }
    }
    return NULL;
  }

}
