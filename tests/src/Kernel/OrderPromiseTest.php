<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\DeliveryPromiseCalculator;
use Drupal\commerce_delivery_promise\Engine\TimelineAggregator;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\commerce_delivery_promise_test\EventSubscriber\WarehouseSubscriber;
use Drupal\commerce_product\Entity\ProductVariationType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests promises for carts and order items, with per-warehouse cutoffs.
 *
 * The made-up ERP ships SKUs starting "NW-" from a Northwind warehouse with
 * its own calendar and a noon cutoff; everything else ships from Acme's,
 * with the policy's 14:00 cutoff.
 */
#[CoversClass(DeliveryPromiseCalculator::class)]
#[CoversClass(TimelineAggregator::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class OrderPromiseTest extends DeliveryPromiseKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['commerce_delivery_promise_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createPolicy();
    $this->createCalendar('northwind', 'America/Chicago');
    \Drupal::state()->set(WarehouseSubscriber::STATE, [
      'warehouses' => ['NW-' => ['calendar' => 'northwind', 'cutoff' => '12:00']],
    ]);
  }

  /**
   * A cart ships with its later warehouse and counts to the deciding cutoff.
   */
  public function testCartCombinesWarehouses(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $lamp = $this->createVariation('NW-LAMP', [$this->store]);
    $cart = $this->createCart($this->store, [[$tee, '2'], [$lamp, '1']]);
    $result = $this->calculator()->forOrder($cart, $this->at('2026-11-30 10:00'));

    $this->assertSame([
      'Mon 2026-11-30 12:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04',
      'Tue 2026-12-01 12:00 > ship 2026-12-01, arrive 2026-12-03/2026-12-07',
      'Wed 2026-12-02 12:00 > ship 2026-12-02, arrive 2026-12-04/2026-12-08',
    ], $this->describe($result));

    $items = $cart->getItems();
    $this->assertSame(['order_item:' . $items[0]->id(), 'order_item:' . $items[1]->id()], array_keys($result->getChildren()));
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($result->getChildren()['order_item:' . $items[0]->id()], 1)[0]);
    $this->assertSame('Mon 2026-11-30 12:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($result->getChildren()['order_item:' . $items[1]->id()], 1)[0]);
    $this->assertSame('northwind', $result->getChildren()['order_item:' . $items[1]->id()]->inputs?->getCalendarId());
    $this->assertTrue($result->partsDiffer());
    $this->assertContains(WarehouseSubscriber::TAG, $result->getCacheTags());
    $this->assertContains('commerce_order:' . $cart->id(), $result->getCacheTags());

    // Between the two cutoffs, the cart already ships tomorrow.
    $this->assertSame('Tue 2026-12-01 12:00 > ship 2026-12-01, arrive 2026-12-03/2026-12-07', $this->describe($this->calculator()->forOrder($cart, $this->at('2026-11-30 13:00')), 1)[0]);
  }

  /**
   * One line without a promise leaves the cart without one, not a wrong one.
   */
  public function testWithheldLine(): void {
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['withhold' => ['NW-LAMP']]);
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $lamp = $this->createVariation('NW-LAMP', [$this->store]);
    $cart = $this->createCart($this->store, [[$tee, '1'], [$lamp, '1']]);
    $result = $this->calculator()->forOrder($cart, $this->at('2026-11-30 10:00'));
    $this->assertFalse($result->hasPromise());
    $this->assertSame(PromiseResult::REASON_INCOMPLETE, $result->getReason());
    $children = array_values($result->getChildren());
    $this->assertTrue($children[0]->hasPromise());
    $this->assertSame('erp_unavailable', $children[1]->getReason());
  }

  /**
   * Types the policy leaves out are skipped, not counted as missing.
   */
  public function testExcludedLines(): void {
    ProductVariationType::create(['id' => 'gift_card', 'label' => 'Gift card', 'orderItemType' => 'default'])->save();
    $policy = $this->loadPolicy();
    $policy->set('variation_types', ['default'])->save();
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $gift = $this->createVariation('ACME-GIFT', [$this->store], [], 'gift_card');
    $result = $this->calculator()->forOrder($this->createCart($this->store, [[$tee, '1'], [$gift, '1']]), $this->at('2026-11-30 10:00'));
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($result, 1)[0]);

    // Two lines promised alike and one left out: there is nothing to list
    // line by line.
    $cap = $this->createVariation('ACME-CAP', [$this->store]);
    $alike = $this->calculator()->forOrder($this->createCart($this->store, [[$tee, '1'], [$cap, '1'], [$gift, '1']]), $this->at('2026-11-30 10:00'));
    $this->assertFalse($alike->partsDiffer());
    $summary = $this->container->get('commerce_delivery_promise.renderer')->buildSummary($alike);
    $this->assertSame([], $summary['#parts']);

    $only_gift = $this->calculator()->forOrder($this->createCart($this->store, [[$gift, '1']]), $this->at('2026-11-30 10:00'));
    $this->assertSame(PromiseResult::REASON_EMPTY, $only_gift->getReason());
  }

  /**
   * An order item on its own.
   */
  public function testOrderItem(): void {
    $lamp = $this->createVariation('NW-LAMP', [$this->store]);
    $cart = $this->createCart($this->store, [[$lamp, '3']]);
    $item = $cart->getItems()[0];
    $result = $this->calculator()->forOrderItem($item, $this->at('2026-11-30 10:00'));
    $this->assertSame('order_item', $result->subject);
    $this->assertSame('Mon 2026-11-30 12:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($result, 1)[0]);
    $this->assertContains('commerce_order_item:' . $item->id(), $result->getCacheTags());
    // An empty cart has nothing to promise.
    $cart->removeItem($item)->save();
    $this->assertSame(PromiseResult::REASON_EMPTY, $this->calculator()->forOrder($cart, $this->at('2026-11-30 10:00'))->getReason());
  }

}
