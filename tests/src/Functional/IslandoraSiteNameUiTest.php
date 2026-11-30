<?php

namespace Drupal\Tests\islandora_site_name\Functional;

use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests installing the module and setting it up as its README describes.
 *
 * @group islandora_site_name
 */
#[RunTestsInSeparateProcesses]
class IslandoraSiteNameUiTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'islandora_site_name',
    'search_api_db',
    'node',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The index's admin path.
   *
   * @var string
   */
  protected string $indexPath = 'admin/config/search/search-api/index/content';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    Server::create([
      'id' => 'database',
      'name' => 'Database',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => ['database' => 'default:default'],
    ])->save();
    Index::create([
      'id' => 'content',
      'name' => 'Content',
      'status' => TRUE,
      'server' => 'database',
      'datasource_settings' => ['entity:node' => []],
      'tracker_settings' => ['default' => []],
    ])->save();

    $this->drupalLogin($this->drupalCreateUser(['administer search_api']));
  }

  /**
   * Tests that the module installs with its declared dependencies.
   */
  public function testInstalled() {
    $module_handler = $this->container->get('module_handler');
    foreach (['islandora_site_name', 'search_api', 'search_api_solr'] as $module) {
      $this->assertTrue($module_handler->moduleExists($module), $module);
    }
    $definitions = $this->container
      ->get('plugin.manager.search_api.processor')
      ->getDefinitions();
    $this->assertArrayHasKey('islandora_site_name', $definitions);
    $this->assertArrayHasKey('islandora_domain_name', $definitions);
  }

  /**
   * Tests enabling both processors and adding their fields in the UI.
   */
  public function testSetUpThroughUi() {
    $this->drupalGet($this->indexPath . '/processors');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Islandora Site Name');
    $this->assertSession()->pageTextContains('Add index for title of an Islandora site');
    $this->assertSession()->pageTextContains('Islandora Domain Name');
    $this->submitForm([
      'status[islandora_site_name]' => 1,
      'status[islandora_domain_name]' => 1,
    ], 'Save');
    $this->assertSession()->pageTextContains('The indexing workflow was successfully edited.');

    $index = $this->loadIndex();
    $this->assertTrue($index->isValidProcessor('islandora_site_name'));
    $this->assertTrue($index->isValidProcessor('islandora_domain_name'));

    // Both properties are offered under "General" (no datasource).
    $this->drupalGet($this->indexPath . '/fields/add/nojs', [
      'query' => ['datasource' => ''],
    ]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('name="search_api_islandora_site_name"');
    $this->assertSession()->responseContains('name="search_api_islandora_domain_name"');
    $this->submitForm([], 'search_api_islandora_site_name');
    $this->assertSession()->pageTextContains('Field Islandora Site Name was added to the index.');
    $this->submitForm([], 'search_api_islandora_domain_name');
    $this->assertSession()->pageTextContains('Field Islandora Domain Name was added to the index.');

    // The fields are kept in the index's temporary copy until saved.
    $this->drupalGet($this->indexPath . '/fields');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('value="Islandora Site Name"');
    $this->assertSession()->responseContains('value="Islandora Domain Name"');
    $this->submitForm([], 'Save changes');
    $this->assertSession()->pageTextContains('The changes were successfully saved.');

    $fields = [];
    foreach ($this->loadIndex()->getFields() as $field) {
      $fields[$field->getPropertyPath()] = $field;
    }
    foreach (['site', 'domain'] as $type) {
      $field = $fields["search_api_islandora_{$type}_name"] ?? NULL;
      $this->assertNotNull($field, $type);
      $this->assertNull($field->getDatasourceId());
      $this->assertSame('string', $field->getType());
    }
  }

  /**
   * Loads the index, bypassing the static cache.
   *
   * @return \Drupal\search_api\IndexInterface
   *   The index.
   */
  protected function loadIndex() {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('search_api_index');
    $storage->resetCache();
    return $storage->load('content');
  }

}
