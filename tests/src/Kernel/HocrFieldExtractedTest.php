<?php

namespace Drupal\Tests\islandora_iiif_hocr_extend\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Plugin\search_api\data_type\value\TextValueInterface;
use Drupal\search_api\Processor\ProcessorPropertyInterface;
use Drupal\search_api\Utility\Utility;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "Islandora hOCR Extracted field" Search API processor.
 *
 * Sets up the Islandora Lite data model: an object node references its media
 * in field_islandora_object_media, and each media has a media use term
 * (field_media_use) whose field_external_uri says what the file is. The
 * processor indexes the text of the node's first hOCR file that anonymous
 * users can see.
 *
 * @group islandora_iiif_hocr_extend
 */
#[RunTestsInSeparateProcesses]
class HocrFieldExtractedTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * The media use URI of hOCR files.
   */
  const HOCR_USE = 'https://discoverygarden.ca/use#hocr';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'filter',
    'text',
    'file',
    'image',
    'media',
    'link',
    'taxonomy',
    'language',
    'search_api',
    'search_api_db',
    'search_api_solr',
    'islandora_hocr',
    'islandora_iiif_hocr_extend',
  ];

  /**
   * The search index.
   *
   * @var \Drupal\search_api\IndexInterface
   */
  protected IndexInterface $index;

  /**
   * The "hOCR" media use term.
   *
   * @var \Drupal\taxonomy\TermInterface
   */
  protected TermInterface $hocrUse;

  /**
   * The "Original File" media use term.
   *
   * @var \Drupal\taxonomy\TermInterface
   */
  protected TermInterface $originalUse;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['system', 'user', 'field', 'media', 'search_api']);
    user_role_grant_permissions('anonymous', ['access content', 'view media']);

    // Media use vocabulary, as in Islandora.
    Vocabulary::create(['vid' => 'islandora_media_use', 'name' => 'Media use'])
      ->save();
    $this->addField('taxonomy_term', 'islandora_media_use', 'field_external_uri', 'link');
    $this->hocrUse = $this->createUseTerm('hOCR', self::HOCR_USE);
    $this->originalUse = $this->createUseTerm('Original File', 'http://pcdm.org/use#OriginalFile');

    // A file media type with a media use field.
    $this->createMediaType('file', ['id' => 'file', 'label' => 'File']);
    $this->addField('media', 'file', 'field_media_use', 'entity_reference', [
      'target_type' => 'taxonomy_term',
    ]);

    // Repository items reference their media; pages don't.
    NodeType::create(['type' => 'islandora_object', 'name' => 'Object'])
      ->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->addField('node', 'islandora_object', 'field_islandora_object_media', 'entity_reference', [
      'target_type' => 'media',
    ], -1);

    Server::create([
      'id' => 'database',
      'name' => 'Database',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => [
        'min_chars' => 1,
        'database' => 'default:default',
      ],
    ])->save();
    $this->index = Index::create([
      'id' => 'content',
      'name' => 'Content',
      'status' => TRUE,
      'server' => 'database',
      'datasource_settings' => [
        'entity:node' => [],
        'entity:media' => [],
      ],
      'tracker_settings' => ['default' => []],
      'processor_settings' => [
        'islandora_hocr_extracted_field' => [],
      ],
      'field_settings' => [
        'hocr_text' => [
          'label' => 'HOCR Plain Text',
          'datasource_id' => 'entity:node',
          'property_path' => 'islandora_hocr_extracted_field:content',
          'type' => 'text',
        ],
        'hocr_uri' => [
          'label' => 'HOCR URI',
          'datasource_id' => 'entity:node',
          'property_path' => 'islandora_hocr_extracted_field:uri',
          'type' => 'string',
        ],
      ],
      'options' => ['index_directly' => FALSE],
    ]);
    $this->index->save();
  }

  /**
   * Tests the processor's definition and the property it adds.
   */
  public function testPropertyDefinitions() {
    $processor = $this->index->getProcessor('islandora_hocr_extracted_field');
    $this->assertNotNull($processor);
    $this->assertTrue($processor->isLocked());
    $this->assertTrue($processor->isHidden());

    $properties = $this->index->getPropertyDefinitions('entity:node');
    $this->assertArrayHasKey('islandora_hocr_extracted_field', $properties);
    $property = $properties['islandora_hocr_extracted_field'];
    $this->assertInstanceOf(ProcessorPropertyInterface::class, $property);
    $this->assertSame('islandora_hocr_extracted_field', $property->getProcessorId());
    $this->assertSame(['uri', 'content'], array_keys($property->getPropertyDefinitions()));

    // Only nodes get the property.
    $this->assertArrayNotHasKey('islandora_hocr_extracted_field', $this->index->getPropertyDefinitions('entity:media'));
    $this->assertArrayNotHasKey('islandora_hocr_extracted_field', $this->index->getPropertyDefinitions(NULL));
  }

  /**
   * Tests indexing the text of a Tesseract hOCR file.
   */
  public function testExtractsText() {
    $media = $this->createMedia($this->fixture(), $this->hocrUse);
    $node = $this->createObject([$media]);

    // Tags and whitespace are gone, and words hyphenated across lines are
    // joined.
    $this->assertSame([' Letters from Scarborough, 1923 '], $this->extract($node, 'hocr_text'));
    $this->assertSame([$this->fileUri($media)], $this->extract($node, 'hocr_uri'));

    // The node (and its media) are indexed, and the node is found by a word
    // from its hOCR.
    $this->assertSame(2, $this->index->indexItems());
    $results = $this->index->query()->keys('Scarborough')->execute();
    $this->assertSame([$this->itemId($node)], array_keys($results->getResultItems()));
  }

  /**
   * Tests that HTML entities in the hOCR are indexed as the text they encode.
   *
   * Tesseract escapes &, <, >, " and ' in recognised text, so every
   * apostrophe in a document reaches the hOCR file as "&#39;".
   */
  public function testDecodesEntities() {
    $hocr = "<span class='ocrx_word'>don&#39;t</span>\n"
      . "<span class='ocrx_word'>AT&amp;T</span>\n"
      . "<span class='ocrx_word'>&lt;sic&gt;</span>\n"
      . "<span class='ocrx_word'>&quot;Hello&quot;</span>";
    $node = $this->createObject([$this->createMedia($hocr, $this->hocrUse)]);

    $this->assertSame(['don\'t AT&T <sic> "Hello"'], $this->extract($node, 'hocr_text'));
  }

  /**
   * Tests nodes without the media field: no values, no error.
   */
  public function testNodeWithoutMediaField() {
    $page = Node::create(['type' => 'page', 'title' => 'About']);
    $page->save();

    $this->assertSame([], $this->extract($page, 'hocr_text'));
    $this->assertSame([], $this->extract($page, 'hocr_uri'));
    $this->assertSame(1, $this->index->indexItems());
  }

  /**
   * Tests objects without hOCR media.
   */
  public function testObjectWithoutHocr() {
    $original = $this->createMedia('not hOCR', $this->originalUse);
    $with_original = $this->createObject([$original]);
    $without_media = $this->createObject([]);

    foreach ([$with_original, $without_media] as $node) {
      $this->assertSame([], $this->extract($node, 'hocr_text'));
      $this->assertSame([], $this->extract($node, 'hocr_uri'));
    }
  }

  /**
   * Tests media without a media use, or with a use term without a URI.
   */
  public function testMediaWithoutUse() {
    $no_use = $this->createMedia('no use', NULL);
    $no_uri = $this->createMedia('no URI', $this->createUseTerm('Unknown', NULL));

    // A media type without the media use field.
    $type = $this->createMediaType('file', ['id' => 'document']);
    $file = File::create(['uri' => 'public://document.txt', 'status' => 1]);
    file_put_contents($file->getFileUri(), 'document');
    $file->save();
    $no_field = Media::create([
      'bundle' => 'document',
      'name' => 'Document',
      $type->getSource()->getConfiguration()['source_field'] => $file->id(),
    ]);
    $no_field->save();

    $hocr = $this->createMedia('<p>Page text</p>', $this->hocrUse);
    $node = $this->createObject([$no_use, $no_uri, $no_field, $hocr]);

    $this->assertSame(['Page text'], $this->extract($node, 'hocr_text'));
  }

  /**
   * Tests that the first hOCR file anonymous users can see is used.
   */
  public function testFirstAccessibleHocr() {
    $unpublished = $this->createMedia('<p>Draft</p>', $this->hocrUse, ['status' => 0]);
    $first = $this->createMedia('<p>First</p>', $this->hocrUse);
    $second = $this->createMedia('<p>Second</p>', $this->hocrUse);
    $node = $this->createObject([$unpublished, $first, $second]);

    $this->assertSame(['First'], $this->extract($node, 'hocr_text'));
    $this->assertSame([$this->fileUri($first)], $this->extract($node, 'hocr_uri'));

    // Nothing is indexed when no hOCR file is public.
    $node = $this->createObject([$unpublished]);
    $this->assertSame([], $this->extract($node, 'hocr_text'));
  }

  /**
   * Tests an hOCR file missing on disk: no text and no PHP warning.
   */
  public function testMissingFile() {
    $media = $this->createMedia('<p>Gone</p>', $this->hocrUse);
    unlink($this->fileUri($media));
    $node = $this->createObject([$media]);

    $this->assertSame([], $this->extract($node, 'hocr_text'));
    $this->assertSame([$this->fileUri($media)], $this->extract($node, 'hocr_uri'));
  }

  /**
   * Tests an empty hOCR file: no text.
   */
  public function testEmptyFile() {
    $node = $this->createObject([$this->createMedia('', $this->hocrUse)]);

    $this->assertSame('', trim(implode('', $this->extract($node, 'hocr_text'))));
  }

  /**
   * Tests hOCR that is not well-formed: its text is still indexed.
   */
  public function testMalformedHocr() {
    $broken = $this->createObject([
      $this->createMedia("<html><body><span class='ocrx_word'>Broken <b>markup", $this->hocrUse),
    ]);
    $plain = $this->createObject([
      $this->createMedia("Plain\n\ttext,  no\r\ntags", $this->hocrUse),
    ]);

    $this->assertSame(['Broken markup'], $this->extract($broken, 'hocr_text'));
    $this->assertSame(['Plain text, no tags'], $this->extract($plain, 'hocr_text'));
  }

  /**
   * Tests a large hOCR file (about 4 MB, 40,000 words).
   */
  public function testLargeHocr() {
    $words = [];
    $hocr = '';
    for ($i = 0; $i < 40000; $i++) {
      $words[] = 'word' . $i;
      $hocr .= "    <span class='ocrx_word' id='word_1_$i' title='bbox 1 2 3 4; x_wconf 95'>word$i</span>\n";
      if ($i % 10 === 9) {
        $hocr .= "   </span>\n   <span class='ocr_line' id='line_1_$i' title=\"bbox 1 2 3 4; baseline 0 -10\">\n";
      }
    }
    $hocr = "<html>\n <body>\n  <span class='ocr_line'>\n" . $hocr . "  </span>\n </body>\n</html>\n";
    $this->assertGreaterThan(4000000, strlen($hocr));
    $node = $this->createObject([$this->createMedia($hocr, $this->hocrUse)]);

    $this->assertSame([' ' . implode(' ', $words) . ' '], $this->extract($node, 'hocr_text'));
  }

  /**
   * Tests that media items get nothing from the processor.
   */
  public function testMediaItems() {
    $media = $this->createMedia('<p>Text</p>', $this->hocrUse);
    $item = $this->createItem($media);

    $this->assertArrayNotHasKey('hocr_text', $item->getFields());
    $this->assertArrayNotHasKey('hocr_uri', $item->getFields());
  }

  /**
   * Creates a field on an entity bundle.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $bundle
   *   The bundle.
   * @param string $field_name
   *   The field name.
   * @param string $type
   *   The field type.
   * @param array $storage_settings
   *   (optional) The field storage settings.
   * @param int $cardinality
   *   (optional) The field cardinality.
   */
  protected function addField(string $entity_type, string $bundle, string $field_name, string $type, array $storage_settings = [], int $cardinality = 1): void {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'type' => $type,
      'settings' => $storage_settings,
      'cardinality' => $cardinality,
    ])->save();
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'bundle' => $bundle,
    ])->save();
  }

  /**
   * Creates a media use term.
   *
   * @param string $name
   *   The term name.
   * @param string|null $uri
   *   The term's external URI, if any.
   *
   * @return \Drupal\taxonomy\TermInterface
   *   The term.
   */
  protected function createUseTerm(string $name, ?string $uri): TermInterface {
    $term = Term::create(['vid' => 'islandora_media_use', 'name' => $name]);
    if ($uri !== NULL) {
      $term->set('field_external_uri', ['uri' => $uri]);
    }
    $term->save();
    return $term;
  }

  /**
   * Creates a file media.
   *
   * @param string $contents
   *   The file contents.
   * @param \Drupal\taxonomy\TermInterface|null $use
   *   The media use term, if any.
   * @param array $values
   *   (optional) Extra media values.
   *
   * @return \Drupal\media\MediaInterface
   *   The media.
   */
  protected function createMedia(string $contents, ?TermInterface $use, array $values = []): MediaInterface {
    $uri = 'public://' . $this->randomMachineName() . '.hocr';
    file_put_contents($uri, $contents);
    $file = File::create(['uri' => $uri, 'status' => 1]);
    $file->save();

    $media = Media::create($values + [
      'bundle' => 'file',
      'name' => $this->randomMachineName(),
      'field_media_file' => $file->id(),
      'field_media_use' => $use?->id(),
    ]);
    $media->save();
    return $media;
  }

  /**
   * Creates an object node referencing media.
   *
   * @param \Drupal\media\MediaInterface[] $media
   *   The media, in order.
   *
   * @return \Drupal\node\NodeInterface
   *   The node.
   */
  protected function createObject(array $media): NodeInterface {
    $node = Node::create([
      'type' => 'islandora_object',
      'title' => $this->randomMachineName(),
      'field_islandora_object_media' => $media,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Returns the URI of a media's file.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media.
   *
   * @return string
   *   The file URI.
   */
  protected function fileUri(MediaInterface $media): string {
    return $media->get('field_media_file')->entity->getFileUri();
  }

  /**
   * Returns the contents of the sample hOCR file.
   *
   * @return string
   *   A page of Tesseract hOCR.
   */
  protected function fixture(): string {
    return file_get_contents(__DIR__ . '/../../fixtures/page.hocr');
  }

  /**
   * Returns the search item ID of an entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   *
   * @return string
   *   The combined item ID, e.g. "entity:node/1:en".
   */
  protected function itemId(ContentEntityInterface $entity): string {
    return Utility::createCombinedId(
      'entity:' . $entity->getEntityTypeId(),
      $entity->id() . ':' . $entity->language()->getId()
    );
  }

  /**
   * Creates a search item for an entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   *
   * @return \Drupal\search_api\Item\ItemInterface
   *   The item, with its fields not yet extracted.
   */
  protected function createItem(ContentEntityInterface $entity) {
    return $this->container->get('search_api.fields_helper')
      ->createItemFromObject($this->index, $entity->getTypedData(), $this->itemId($entity));
  }

  /**
   * Extracts one field's values for an entity, as indexing would.
   *
   * Any PHP warning or notice raised meanwhile fails the test.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string $field_id
   *   The index field ID.
   *
   * @return array
   *   The field values, text values as strings.
   */
  protected function extract(ContentEntityInterface $entity, string $field_id): array {
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
      if (!(error_reporting() & $severity) || $severity === E_USER_DEPRECATED) {
        return FALSE;
      }
      throw new \ErrorException($message, 0, $severity, $file, $line);
    });
    try {
      $values = $this->createItem($entity)->getField($field_id)->getValues();
    }
    finally {
      restore_error_handler();
    }
    // Fields of type "text" hold text value objects.
    return array_map(static function ($value) {
      return $value instanceof TextValueInterface ? $value->getText() : $value;
    }, $values);
  }

}
