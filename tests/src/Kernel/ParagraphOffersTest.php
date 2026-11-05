<?php

namespace Drupal\Tests\mna_offers\Kernel;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mna_offers\Entity\Offer;
use Drupal\mna_offers\Entity\OfferInterface;
use Drupal\mna_offers\Site\ParagraphCouponAdapter;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests offers on a Paragraphs dealer site, from dates to migrating a page.
 */
#[Group('mna_offers')]
#[RunTestsInSeparateProcesses]
class ParagraphOffersTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'file',
    'datetime',
    'entity_reference_revisions',
    'paragraphs',
    'mna_offers',
  ];

  /**
   * The site adapter.
   *
   * @var \Drupal\mna_offers\Site\ParagraphCouponAdapter
   */
  protected $adapter;

  /**
   * Today in the site timezone, as Y-m-d.
   */
  protected string $today;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('mna_offer');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'field', 'node']);

    // The coupon and a section paragraph, as the Paragraphs dealer sites have
    // them, and a page whose body takes both.
    foreach (['coupon' => 'Coupon', 'text' => 'Text'] as $type => $label) {
      ParagraphsType::create(['id' => $type, 'label' => $label])->save();
    }
    foreach (['field_title' => ['coupon', 'text'], 'field_expiration' => ['coupon']] as $name => $bundles) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'paragraph', 'type' => 'string'])->save();
      foreach ($bundles as $bundle) {
        FieldConfig::create(['field_name' => $name, 'entity_type' => 'paragraph', 'bundle' => $bundle])->save();
      }
    }
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_content',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_content',
      'entity_type' => 'node',
      'bundle' => 'page',
      'settings' => [
        'handler' => 'default:paragraph',
        'handler_settings' => ['target_bundles' => ['coupon' => 'coupon', 'text' => 'text']],
      ],
    ])->save();

    $this->adapter = $this->container->get('mna_offers.adapter');
    $this->adapter->install();
    $this->today = $this->container->get('mna_offers.clock')->today();
  }

  /**
   * Installing adds the Offers paragraph wherever a coupon can go.
   */
  public function testInstallAllowsOffersWhereCouponsGo(): void {
    $this->assertSame('paragraphs', $this->adapter->id());
    $this->assertNotNull(ParagraphsType::load('mna_offers_slot'));
    $bundles = FieldConfig::loadByName('node', 'page', 'field_content')->getSetting('handler_settings')['target_bundles'];
    $this->assertArrayHasKey('mna_offers_slot', $bundles);
  }

  /**
   * A placement shows exactly the offers inside their dates, in order.
   */
  public function testRunningOffersFollowTheirDates(): void {
    $slot = 'p:spot';
    $this->offer('Ended yesterday', [$slot], ['end_date' => $this->shift(-1)]);
    $last_day = $this->offer('Last day today', [$slot], ['end_date' => $this->today, 'weight' => 1]);
    $first_day = $this->offer('First day today', [$slot], ['start_date' => $this->today]);
    $tomorrow = $this->offer('Starts tomorrow', [$slot], ['start_date' => $this->shift(1)]);
    $off = $this->offer('Turned off', [$slot], ['status' => 0]);
    $this->offer('On another page', ['p:elsewhere']);

    $titles = array_map(fn(OfferInterface $offer) => $offer->label(), array_values($this->container->get('mna_offers.placement_renderer')->activeOffers($slot)));
    $this->assertSame(['First day today', 'Last day today'], $titles);

    $this->assertSame('live', $last_day->getStatusLabel());
    $this->assertSame('live', $first_day->getStatusLabel());
    $this->assertSame('scheduled', $tomorrow->getStatusLabel());
    $this->assertSame('unpublished', $off->getStatusLabel());
  }

  /**
   * Changing the end date rewrites the printed line in the dealer's words.
   */
  public function testEndDateRewritesThePrintedLine(): void {
    $offer = $this->offer('Spring tune-up', ['p:spot'], ['end_date' => '2099-06-30'], 'Offer ends June 30th, 2099');
    $this->assertSame('Offer ends June 30th, 2099', $this->reload($offer)->getComponent()->get('field_expiration')->value);
    $offer->set('end_date', '2099-12-31');
    $offer->save();
    $this->assertSame('Offer ends December 31st, 2099', $this->reload($offer)->getComponent()->get('field_expiration')->value);

    // Dropping the end date drops a line that states a date.
    $offer = $this->reload($offer);
    $offer->set('end_date', NULL);
    $offer->save();
    $this->assertTrue($this->reload($offer)->getComponent()->get('field_expiration')->isEmpty());
  }

  /**
   * A page shows its offers in place, but its own field never changes.
   */
  public function testPageKeepsItsOffersSpot(): void {
    $spot = Paragraph::create(['type' => 'mna_offers_slot']);
    $node = $this->page([$this->coupon('On the page'), $spot]);
    $this->offer('Running offer', ['p:' . $spot->uuid()]);
    $this->offer('Second offer', ['p:' . $spot->uuid()], ['weight' => 1]);
    $offers = $this->container->get('entity_type.manager')->getStorage('mna_offer')->loadMultiple();

    // Themes see the offers' coupons as the field's own items, in place.
    mna_offers_entity_prepare_view('node', [$node], [], 'full');
    $this->assertSame(['On the page', 'Running offer', 'Second offer'], $this->titles($node));

    // Saved mid-request, even as a new revision, the page keeps its spot.
    $node->setNewRevision(TRUE);
    $node->save();
    $stored = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $this->assertSame(['coupon', 'mna_offers_slot'], $this->bundles($stored));
    $this->assertSame($spot->uuid(), $stored->get('field_content')[1]->entity->uuid());
    foreach ($offers as $offer) {
      $this->assertSame('mna_offer', $this->reload($offer)->getComponent()->get('parent_type')->value);
    }

    // Rendered to a visitor, it shows the offers and is restored once drawn.
    $this->container->get('theme_installer')->install(['stark']);
    // The first user is the super user, so take a second one.
    $this->createUser();
    $this->setUpCurrentUser([], ['access content', 'view published mna offers']);
    EntityViewDisplay::create(['targetEntityType' => 'node', 'bundle' => 'page', 'mode' => 'default', 'status' => TRUE])
      ->setComponent('field_content', ['type' => 'entity_reference_revisions_entity_view'])
      ->save();
    foreach (['coupon', 'mna_offers_slot'] as $bundle) {
      $display = EntityViewDisplay::create([
        'targetEntityType' => 'paragraph',
        'bundle' => $bundle,
        'mode' => 'default',
        'status' => TRUE,
      ]);
      if ($bundle === 'coupon') {
        $display->setComponent('field_title', ['type' => 'string']);
      }
      $display->save();
    }
    $build = $this->container->get('entity_type.manager')->getViewBuilder('node')->view($stored);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('On the page', $html);
    $this->assertStringContainsString('Running offer', $html);
    $this->assertSame(['coupon', 'mna_offers_slot'], $this->bundles($stored));
  }

  /**
   * Migrating a page and returning it gives back the same page.
   */
  public function testMigrateAndReturnRoundTrip(): void {
    $node = $this->page([
      $this->coupon('First', 'Expires June 30, 2020'),
      $this->coupon('Second'),
      Paragraph::create(['type' => 'text', 'field_title' => 'Between']),
      $this->coupon('Third', 'Ends December 31st, 2099'),
    ]);
    $importer = $this->container->get('mna_offers.importer');

    $plan = $importer->plan();
    $outcomes = array_column($plan[$node->id()]['items'], 'outcome', 'title');
    $this->assertSame(['First' => 'expired', 'Second' => 'show', 'Third' => 'ends'], $outcomes);
    $this->assertSame(2, $plan[$node->id()]['placements']);

    $record = $importer->importPage((int) $node->id(), []);
    $this->assertCount(3, $record['created']);
    $migrated = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $this->assertSame(['mna_offers_slot', 'text', 'mna_offers_slot'], $this->bundles($migrated));
    $third = Offer::load(end($record['created']));
    $this->assertSame('2099-12-31', $third->getEndDate());
    // A passed date keeps showing unless the reviewer takes it down.
    $first = Offer::load(reset($record['created']));
    $this->assertNull($first->getEndDate());
    $this->assertNotEmpty($first->get('review_note')->value);

    // What visitors see is unchanged.
    mna_offers_entity_prepare_view('node', [$migrated], [], 'full');
    $this->assertSame(['First', 'Second', 'Between', 'Third'], $this->titles($migrated));
    // As at the end of a render; this is the cached page the return loads.
    ParagraphCouponAdapter::restorePlacementItems($migrated);

    $this->assertSame(2, $importer->returnPage((int) $node->id()));
    $returned = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $this->assertSame(['coupon', 'coupon', 'text', 'coupon'], $this->bundles($returned));
    $this->assertSame(['First', 'Second', 'Between', 'Third'], $this->titles($returned));
    $this->assertEmpty($this->container->get('entity_type.manager')->getStorage('mna_offer')->loadMultiple());
    $this->assertSame([], $importer->importedPages());
  }

  /**
   * Hidden, ended and duplicated coupons keep their own state through both.
   */
  public function testMigrationKeepsEachCouponsState(): void {
    $hidden = $this->coupon('Hidden one');
    $hidden->setUnpublished();
    $first = $this->page([$this->coupon('Same words'), $hidden]);
    $second_hidden = $this->coupon('Same words');
    $second_hidden->setUnpublished();
    $second = $this->page([$second_hidden]);
    $importer = $this->container->get('mna_offers.importer');
    $fingerprints = [];
    $importer->importPage((int) $first->id(), [], $fingerprints);
    $record = $importer->importPage((int) $second->id(), [], $fingerprints);

    // Words alone do not make two coupons one offer: the second page's copy
    // was hidden, so it gets an offer of its own.
    $this->assertCount(1, $record['created']);
    $offers = Offer::loadMultiple();
    $this->assertCount(3, $offers);

    // A hidden coupon becomes a turned-off offer whose content is published,
    // so turning the offer on is all it takes to show it.
    foreach ($offers as $offer) {
      $this->assertTrue($offer->getComponent()->isPublished());
    }
    $off = array_filter($offers, fn(OfferInterface $offer) => !$offer->isPublished());
    $this->assertCount(2, $off);

    // An offer that has ended goes back to the page unpublished.
    $running = array_filter($offers, fn(OfferInterface $offer) => $offer->isPublished());
    $running = reset($running);
    $running->set('end_date', $this->shift(-1));
    $running->save();
    $this->assertSame(1, $importer->returnPage((int) $first->id()));
    $returned = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($first->id());
    $status = array_map(fn($item) => (bool) $item->entity->get('status')->value, iterator_to_array($returned->get('field_content')));
    $this->assertSame([FALSE, FALSE], $status);
  }

  /**
   * A page migrated twice returns everything, and a lost spot keeps its offers.
   */
  public function testReturnAfterSecondMigrationAndLostSpot(): void {
    $node = $this->page([$this->coupon('Original')]);
    $importer = $this->container->get('mna_offers.importer');
    $importer->importPage((int) $node->id(), []);

    // Someone types a new coupon onto the migrated page, and it is migrated.
    $node = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $node->get('field_content')->appendItem($this->coupon('Added later'));
    $node->save();
    $record = $importer->importPage((int) $node->id(), []);
    $this->assertCount(2, $record['placements']);
    $this->assertCount(2, $record['created']);

    // The first spot is then deleted from the page by hand.
    $node = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $node->get('field_content')->removeItem(0);
    $node->save();

    $this->assertSame(1, $importer->returnPage((int) $node->id()));
    $returned = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $this->assertSame(['Added later'], $this->titles($returned));
    // The offer whose spot was gone was not deleted: nothing was put back
    // for it.
    $left = Offer::loadMultiple();
    $this->assertCount(1, $left);
    $this->assertSame('Original', reset($left)->label());
  }

  /**
   * Creates an unsaved coupon.
   */
  protected function coupon(string $title, ?string $expiration = NULL): Paragraph {
    return Paragraph::create(['type' => 'coupon', 'field_title' => $title, 'field_expiration' => $expiration]);
  }

  /**
   * Creates and saves an offer holding a new coupon.
   */
  protected function offer(string $title, array $slots, array $values = [], ?string $expiration = NULL): OfferInterface {
    $offer = Offer::create($values + ['slots' => $slots, 'status' => 1]);
    $this->adapter->saveComponent($this->coupon($title, $expiration), $offer);
    $offer->save();
    return $offer;
  }

  /**
   * Creates and saves a page with the given paragraphs in its body.
   */
  protected function page(array $paragraphs): NodeInterface {
    $node = Node::create(['type' => 'page', 'title' => 'Offers', 'field_content' => $paragraphs]);
    $node->save();
    return $node;
  }

  /**
   * Returns the bundles of a page's body paragraphs, in order.
   */
  protected function bundles(NodeInterface $node): array {
    return array_map(fn($item) => $item->entity->bundle(), iterator_to_array($node->get('field_content')));
  }

  /**
   * Returns the titles of a page's body paragraphs, in order.
   */
  protected function titles(NodeInterface $node): array {
    return array_map(fn($item) => $item->entity->get('field_title')->value, iterator_to_array($node->get('field_content')));
  }

  /**
   * Loads an offer fresh from storage.
   */
  protected function reload(OfferInterface $offer): OfferInterface {
    return $this->container->get('entity_type.manager')->getStorage('mna_offer')->loadUnchanged($offer->id());
  }

  /**
   * Adds days to today.
   */
  protected function shift(int $days): string {
    return (new \DateTimeImmutable($this->today))->modify(sprintf('%+d days', $days))->format('Y-m-d');
  }

}
