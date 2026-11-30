<?php

namespace Drupal\Tests\islandora_iiif_hocr_extend\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the module's page attachments and Views hooks.
 *
 * @group islandora_iiif_hocr_extend
 */
#[RunTestsInSeparateProcesses]
class IslandoraIiifHocrExtendHooksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'views',
    'islandora_iiif_hocr_extend',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'node', 'views']);

    $this->createSearchView('advanced_search');
    $this->createSearchView('crossed_site_advanced_search');
    $this->createSearchView('collection_search');
  }

  /**
   * Tests that every page gets the module's library.
   */
  public function testPageAttachments() {
    $attachments = [];
    $this->container->get('module_handler')
      ->invoke('islandora_iiif_hocr_extend', 'page_attachments', [&$attachments]);
    $this->assertSame(['islandora_iiif_hocr_extend/islandora_iiif_hocr_extend'], $attachments['#attached']['library']);

    $library = $this->container->get('library.discovery')
      ->getLibraryByName('islandora_iiif_hocr_extend', 'islandora_iiif_hocr_extend');
    $this->assertIsArray($library);
    $this->assertContains('core/jquery', $library['dependencies']);
    $this->assertCount(1, $library['js']);
    $this->assertStringEndsWith('js/islandora_iiif_hocr_extend.js', $library['js'][0]['data']);
    $this->assertFileExists($this->root . '/' . $library['js'][0]['data']);
  }

  /**
   * Tests that a search shows "Page" objects on both advanced search views.
   */
  public function testSearchShowsPages() {
    $this->pushRequest('/advanced-search?a%5B0%5D%5Bf%5D=all&a%5B0%5D%5Bv%5D=letter');

    foreach (['advanced_search', 'crossed_site_advanced_search'] as $view_id) {
      foreach (['default', 'page_1'] as $display_id) {
        $this->assertSame(
          ['type', 'islandora_model_1', 'status'],
          $this->filtersAfterPreView($view_id, $display_id),
          "$view_id $display_id"
        );
      }
    }
  }

  /**
   * Tests that without a search, "Page" objects stay filtered out.
   */
  public function testNoSearchKeepsFilters() {
    $this->pushRequest('/advanced-search?page=2&q=letter');

    foreach (['advanced_search', 'crossed_site_advanced_search'] as $view_id) {
      $this->assertSame(
        ['type', 'islandora_model', 'islandora_model_1', 'status'],
        $this->filtersAfterPreView($view_id, 'page_1')
      );
    }
  }

  /**
   * Tests that other views are left alone.
   */
  public function testOtherViewsUnchanged() {
    $this->pushRequest('/collection?a%5B0%5D%5Bf%5D=all&a%5B0%5D%5Bv%5D=letter');

    $this->assertSame(
      ['type', 'islandora_model', 'islandora_model_1', 'status'],
      $this->filtersAfterPreView('collection_search', 'page_1')
    );
  }

  /**
   * Tests that the change is not saved to the view.
   */
  public function testViewNotSaved() {
    $this->pushRequest('/advanced-search?a%5B0%5D%5Bf%5D=all&a%5B0%5D%5Bv%5D=letter');
    $this->filtersAfterPreView('advanced_search', 'page_1');

    $display = View::load('advanced_search')->getDisplay('default');
    $this->assertArrayHasKey('islandora_model', $display['display_options']['filters']);
  }

  /**
   * Creates a view like advanced_search, with its "model" filters.
   *
   * Real sites filter a Search API index with search_api_string filters,
   * whose value is ['min' => '', 'max' => '', 'value' => 'Page']; core's
   * numeric filter has the same value structure.
   *
   * @param string $id
   *   The view ID.
   */
  protected function createSearchView(string $id): void {
    $model_filter = [
      'table' => 'node_field_data',
      'field' => 'nid',
      'plugin_id' => 'numeric',
      'operator' => '!=',
    ];
    View::create([
      'id' => $id,
      'label' => $id,
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_title' => 'Default',
          'display_plugin' => 'default',
          'position' => 0,
          'display_options' => [
            'filters' => [
              'type' => [
                'id' => 'type',
                'table' => 'node_field_data',
                'field' => 'type',
                'plugin_id' => 'bundle',
                'entity_type' => 'node',
                'entity_field' => 'type',
                'value' => ['islandora_object' => 'islandora_object'],
              ],
              'islandora_model' => [
                'id' => 'islandora_model',
                'value' => ['min' => '', 'max' => '', 'value' => 'Page'],
              ] + $model_filter,
              'islandora_model_1' => [
                'id' => 'islandora_model_1',
                'value' => ['min' => '', 'max' => '', 'value' => 'Collection'],
              ] + $model_filter,
              'status' => [
                'id' => 'status',
                'table' => 'node_field_data',
                'field' => 'status',
                'plugin_id' => 'boolean',
                'entity_type' => 'node',
                'entity_field' => 'status',
                'value' => '1',
              ],
            ],
          ],
        ],
        'page_1' => [
          'id' => 'page_1',
          'display_title' => 'Page',
          'display_plugin' => 'page',
          'position' => 1,
          'display_options' => ['path' => str_replace('_', '-', $id)],
        ],
      ],
    ])->save();
  }

  /**
   * Runs a view's pre-execution hooks and returns its filters.
   *
   * @param string $view_id
   *   The view ID.
   * @param string $display_id
   *   The display ID.
   *
   * @return string[]
   *   The IDs of the display's filters after hook_views_pre_view().
   */
  protected function filtersAfterPreView(string $view_id, string $display_id): array {
    $view = Views::getView($view_id);
    $view->setDisplay($display_id);
    $view->preExecute();
    return array_keys($view->display_handler->getOption('filters'));
  }

  /**
   * Pushes a request for a URL onto the request stack.
   *
   * @param string $uri
   *   The request URL.
   */
  protected function pushRequest(string $uri): void {
    $request_stack = $this->container->get('request_stack');
    $request = Request::create($uri);
    $request->setSession($request_stack->getCurrentRequest()->getSession());
    $request_stack->push($request);
  }

}
