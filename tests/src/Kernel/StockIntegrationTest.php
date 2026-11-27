<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_delivery_promise\EventSubscriber\StockSubscriber;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_delivery_promise_test\FrozenTime;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_stock_local\Entity\StockLocation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Commerce Stock integration with its local stock storage.
 *
 * Every other kernel test runs without Commerce Stock, where nothing is
 * ever backordered, which proves the module works without it.
 */
#[CoversClass(StockSubscriber::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class StockIntegrationTest extends DeliveryPromiseKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['commerce_delivery_promise_test'];

  /**
   * The stock location.
   */
  private StockLocation $location;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->enableOptionalModules(['commerce_stock', 'commerce_stock_local']);
    $this->installEntitySchema('commerce_stock_location');
    $this->installConfig(['commerce_stock', 'commerce_stock_local']);
    $this->installSchema('commerce_stock_local', [
      'commerce_stock_transaction',
      'commerce_stock_transaction_type',
      'commerce_stock_location_level',
    ]);
    $this->config('commerce_stock.service_manager')
      ->set('default_service_id', 'local_stock')
      ->set('stock_events_plugin_id', 'core_stock_events')
      ->save();
    $this->location = StockLocation::create(['type' => 'default', 'name' => 'Acme warehouse', 'status' => 1]);
    $this->location->save();
    $this->createPolicy(['backorder_days' => 7]);
  }

  /**
   * Receives stock.
   */
  private function receive(PurchasableEntityInterface $variation, int $quantity): void {
    $this->container->get('commerce_stock.service_manager')->receiveStock($variation, (int) $this->location->id(), '', $quantity, 0, 'USD');
  }

  /**
   * Stock that covers the quantity ships now; stock that does not, later.
   */
  public function testBackorders(): void {
    $monday = $this->at('2026-11-30 10:00');
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $this->receive($tee, 2);
    $calculator = $this->calculator();

    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($calculator->forPurchasable($tee, $this->store, '1', $monday), 1)[0]);
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($calculator->forPurchasable($tee, $this->store, '2', $monday), 1)[0]);
    // Three wanted, two in stock: the policy's seven backorder days.
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-12-09, arrive 2026-12-11/2026-12-15, backordered', $this->describe($calculator->forPurchasable($tee, $this->store, '3', $monday), 1)[0]);

    $cap = $this->createVariation('ACME-CAP', [$this->store]);
    $this->assertTrue($calculator->forPurchasable($cap, $this->store, '1', $monday)->getTimeline()?->current()->backordered);
    // "Always in stock" products never are backordered.
    $cap->set('commerce_stock_always_in_stock', TRUE)->save();
    $this->assertFalse($calculator->forPurchasable($cap, $this->store, '1', $monday)->getTimeline()?->current()->backordered);
  }

  /**
   * Stock changes invalidate what was rendered from the old level.
   */
  public function testCacheability(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $result = $this->calculator()->forPurchasable($tee, $this->store, '1', $this->at('2026-11-30 10:00'));
    $this->assertContains('config:commerce_stock.service_manager', $result->getCacheTags());
    $tag = 'commerce_product_variation:' . $tee->id();
    $this->assertContains($tag, $result->getCacheTags());
    $checksum = $this->container->get('cache_tags.invalidator.checksum');
    $before = $checksum->getCurrentChecksum([$tag]);
    $this->receive($tee, 5);
    $this->assertNotSame($before, $checksum->getCurrentChecksum([$tag]));
  }

  /**
   * Buying the last unit is not a backorder: stock is decremented after.
   */
  public function testLastUnitAtPlacement(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $this->receive($tee, 1);
    $order = $this->createCart($this->store, [[$tee, '1']]);
    FrozenTime::set($this->container->get('keyvalue'), $this->at('2026-11-30 10:00')->getTimestamp());
    $order->getState()->applyTransitionById('place');
    $order->save();
    $order = Order::load($order->id());
    $this->assertNotNull($order);
    $whole = StoredPromises::forOrder($order);
    $this->assertSame('2026-11-30', (string) $whole?->getShipDate());
    $this->assertFalse($whole?->isBackordered());
    // The sale was recorded, so the next customer would be on backorder.
    $this->assertTrue($this->calculator()->forPurchasable($tee, $this->store, '1', $this->at('2026-11-30 10:00'))->getTimeline()?->current()->backordered);
  }

  /**
   * Stock is compared with what the whole order takes of a product.
   */
  public function testSameProductOnSeveralLines(): void {
    $monday = $this->at('2026-11-30 10:00');
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $cap = $this->createVariation('ACME-CAP', [$this->store]);
    $this->receive($tee, 3);
    $this->receive($cap, 5);
    // Two lines of two tees, three in stock: one line cannot be filled.
    $order = $this->createCart($this->store, [[$tee, '2'], [$tee, '2'], [$cap, '1']]);
    $result = $this->calculator()->forOrder($order, $monday);
    $lines = array_values($result->getChildren());
    $this->assertTrue($lines[0]->getTimeline()?->current()->backordered);
    $this->assertTrue($lines[1]->getTimeline()?->current()->backordered);
    $this->assertFalse($lines[2]->getTimeline()?->current()->backordered);
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-12-09, arrive 2026-12-11/2026-12-15, backordered', $this->describe($result, 1)[0]);

    // One line of three is covered; the product page asks for one.
    $order = $this->createCart($this->store, [[$tee, '3']]);
    $this->assertFalse($this->calculator()->forOrder($order, $monday)->getTimeline()?->current()->backordered);
    $this->assertFalse($this->calculator()->forPurchasable($tee, $this->store, '1', $monday)->getTimeline()?->current()->backordered);
  }

}
