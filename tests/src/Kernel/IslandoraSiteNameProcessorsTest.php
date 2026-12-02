<?php

namespace Drupal\Tests\islandora_site_name\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Processor\ProcessorPropertyInterface;
use Drupal\search_api\Utility\Utility;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the "Islandora Site Name" and "Islandora Domain Name" processors.
 *
 * The index runs on the Search API database backend, the same way a site's
 * Solr index uses the processors: both add a general (datasource-less)
 * property, filled for nodes and taxonomy terms only.
 *
 * @group islandora_site_name
 */
#[RunTestsInSeparateProcesses]
class IslandoraSiteNameProcessorsTest extends KernelTestBase {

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
    'taxonomy',
    'search_api',
    'search_api_db',
    'islandora_site_name',
  ];

  /**
   * The search index.
   *
   * @var \Drupal\search_api\IndexInterface
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('node', ['node_access']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['system', 'field', 'search_api']);

    $this->config('system.site')->set('name', 'Digital Collections')->save();
    NodeType::create(['type' => 'islandora_object', 'name' => 'Object'])
      ->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();

    $server = Server::create([
      'id' => 'database',
      'name' => 'Database',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => [
        'min_chars' => 1,
        'database' => 'default:default',
      ],
    ]);
    $server->save();

    $this->index = Index::create([
      'id' => 'content',
      'name' => 'Content',
      'status' => TRUE,
      'server' => 'database',
      'datasource_settings' => [
        'entity:node' => [],
        'entity:taxonomy_term' => [],
        'entity:user' => [],
      ],
      'tracker_settings' => ['default' => []],
      'processor_settings' => [
        'islandora_site_name' => [],
        'islandora_domain_name' => [],
      ],
      'field_settings' => [
        'islandora_site_name' => [
          'label' => 'Islandora Site Name',
          'property_path' => 'search_api_islandora_site_name',
          'type' => 'string',
        ],
        'islandora_domain_name' => [
          'label' => 'Islandora Domain Name',
          'property_path' => 'search_api_islandora_domain_name',
          'type' => 'string',
        ],
      ],
      'options' => ['index_directly' => FALSE],
    ]);
    $this->index->save();

    // The domain processor reads the current request.
    $this->pushRequest('https://collections.example.org/node/1');
  }

  /**
   * Tests the properties both processors add to an index.
   */
  public function testPropertyDefinitions() {
    $properties = $this->index->getPropertyDefinitions(NULL);
    $expected = [
      'search_api_islandora_site_name' => 'islandora_site_name',
      'search_api_islandora_domain_name' => 'islandora_domain_name',
    ];
    foreach ($expected as $property_name => $processor_id) {
      $this->assertArrayHasKey($property_name, $properties);
      $property = $properties[$property_name];
      $this->assertInstanceOf(ProcessorPropertyInterface::class, $property);
      $this->assertSame($processor_id, $property->getProcessorId());
      $this->assertSame('string', $property->getDataType());
    }
    $this->assertSame('Islandora Site Name', (string) $properties['search_api_islandora_site_name']->getLabel());
    $this->assertSame('Islandora Domain Name', (string) $properties['search_api_islandora_domain_name']->getLabel());

    // Neither is offered as a property of a datasource.
    foreach (array_keys($this->index->getDatasources()) as $datasource_id) {
      $properties = $this->index->getPropertyDefinitions($datasource_id);
      $this->assertArrayNotHasKey('search_api_islandora_site_name', $properties);
      $this->assertArrayNotHasKey('search_api_islandora_domain_name', $properties);
    }
  }

  /**
   * Tests the values added to nodes, terms and other entity types.
   */
  public function testFieldValues() {
    $node = $this->createNode();
    $term = $this->createTerm();
    $user = $this->createUser();

    foreach ([$node, $term] as $entity) {
      $this->assertSame(['Digital Collections'], $this->extract($entity, 'islandora_site_name'));
      $this->assertSame(['https://collections.example.org'], $this->extract($entity, 'islandora_domain_name'));
    }

    // Other entity types are left alone.
    $this->assertSame([], $this->extract($user, 'islandora_site_name'));
    $this->assertSame([], $this->extract($user, 'islandora_domain_name'));
  }

  /**
   * Tests indexing: only nodes and terms can be found by site and domain.
   */
  public function testIndexing() {
    $node = $this->createNode();
    $unpublished = $this->createNode(['status' => 0]);
    $term = $this->createTerm();
    $user = $this->createUser();

    $this->assertSame(4, $this->index->indexItems());

    $expected = [
      $this->itemId($node),
      $this->itemId($unpublished),
      $this->itemId($term),
    ];
    sort($expected);
    $this->assertSame($expected, $this->search('islandora_site_name', 'Digital Collections'));
    $this->assertSame($expected, $this->search('islandora_domain_name', 'https://collections.example.org'));
    $this->assertSame([], $this->search('islandora_site_name', 'Other site'));
    $this->assertNotContains($this->itemId($user), $this->search('islandora_site_name', NULL, '<>'));
  }

  /**
   * Tests that the value follows the site name and the request.
   */
  public function testValuesFollowSiteAndRequest() {
    $node = $this->createNode();

    $this->config('system.site')->set('name', 'Doris & Friends')->save();
    $this->pushRequest('http://doris.example.org:8080/search');

    $this->assertSame(['Doris & Friends'], $this->extract($node, 'islandora_site_name'));
    $this->assertSame(['http://doris.example.org:8080'], $this->extract($node, 'islandora_domain_name'));
  }

  /**
   * Tests that an empty site name adds no value.
   */
  public function testEmptySiteName() {
    $node = $this->createNode();
    $this->config('system.site')->set('name', '')->save();

    $this->assertSame([], $this->extract($node, 'islandora_site_name'));
    $this->assertSame(['https://collections.example.org'], $this->extract($node, 'islandora_domain_name'));
  }

  /**
   * Tests that every field on a property gets the value, once.
   */
  public function testSeveralFieldsOnOneProperty() {
    $field = $this->container->get('search_api.fields_helper')
      ->createField($this->index, 'site_facet', [
        'label' => 'Site facet',
        'property_path' => 'search_api_islandora_site_name',
        'type' => 'string',
      ]);
    $this->index->addField($field);
    $this->index->save();

    $node = $this->createNode();
    $this->assertSame(['Digital Collections'], $this->extract($node, 'islandora_site_name'));
    $this->assertSame(['Digital Collections'], $this->extract($node, 'site_facet'));
  }

  /**
   * Tests an index without the processors' fields: nothing is added.
   */
  public function testIndexWithoutFields() {
    $this->index->removeField('islandora_site_name');
    $this->index->removeField('islandora_domain_name');
    $this->index->save();

    $node = $this->createNode();
    $item = $this->createItem($node);
    $this->assertSame([], $item->getFields());
    $this->assertSame(1, $this->index->indexItems());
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

  /**
   * Creates and saves a node.
   *
   * @param array $values
   *   (optional) Extra field values.
   *
   * @return \Drupal\node\Entity\Node
   *   The node.
   */
  protected function createNode(array $values = []): Node {
    $node = Node::create($values + [
      'type' => 'islandora_object',
      'title' => 'Object ' . $this->randomMachineName(),
    ]);
    $node->save();
    return $node;
  }

  /**
   * Creates and saves a taxonomy term.
   *
   * @return \Drupal\taxonomy\Entity\Term
   *   The term.
   */
  protected function createTerm(): Term {
    $term = Term::create(['vid' => 'tags', 'name' => 'Maps']);
    $term->save();
    return $term;
  }

  /**
   * Creates and saves a user.
   *
   * @return \Drupal\user\Entity\User
   *   The user.
   */
  protected function createUser(): User {
    $user = User::create(['name' => $this->randomMachineName()]);
    $user->save();
    return $user;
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
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string $field_id
   *   The index field ID.
   *
   * @return array
   *   The field values.
   */
  protected function extract(ContentEntityInterface $entity, string $field_id): array {
    return $this->createItem($entity)->getField($field_id)->getValues();
  }

  /**
   * Searches the index on one field.
   *
   * @param string $field_id
   *   The index field ID.
   * @param string|null $value
   *   The value to look for.
   * @param string $operator
   *   (optional) The condition operator.
   *
   * @return string[]
   *   The IDs of the matching items, sorted.
   */
  protected function search(string $field_id, ?string $value, string $operator = '='): array {
    $ids = array_keys($this->index->query()
      ->addCondition($field_id, $value, $operator)
      ->execute()
      ->getResultItems());
    sort($ids);
    return $ids;
  }

}
