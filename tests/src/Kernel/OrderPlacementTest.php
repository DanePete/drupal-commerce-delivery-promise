<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\EventSubscriber\OrderPlacementSubscriber;
use Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_delivery_promise_test\EventSubscriber\WarehouseSubscriber;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Tests\commerce_delivery_promise\Traits\CollectingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the promise is stored when an order is placed, and kept.
 */
#[CoversClass(OrderPlacementSubscriber::class)]
#[CoversClass(StoredPromises::class)]
#[CoversClass(DeliveryPromiseItem::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class OrderPlacementTest extends DeliveryPromiseKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['commerce_delivery_promise_test'];

  /**
   * Collects the module's log messages.
   */
  private CollectingLogger $logger;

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
    $this->logger = new CollectingLogger();
    $this->container->get('logger.factory')->addLogger($this->logger);
  }

  /**
   * Places an order at a frozen time and reloads it.
   */
  private function place(OrderInterface $order, string $at): OrderInterface {
    $this->freezeClock($this->at($at)->getTimestamp());
    $order->getState()->applyTransitionById('place');
    $order->save();
    $this->container->get('entity_type.manager')->getStorage('commerce_order')->resetCache();
    $reloaded = Order::load($order->id());
    $this->assertInstanceOf(OrderInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * A customer whose order is promised other than checkout said is told.
   *
   * Checkout stores what it showed when the customer completes its step;
   * the order is placed in a later request (a payment step, an offsite
   * gateway's return). Northwind's noon cutoff decides the order until noon,
   * Acme's 14:00 one only the tee's own promise after it.
   */
  public function testShownPromiseChanged(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $lamp = $this->createVariation('NW-LAMP', [$this->store]);
    $messenger = $this->container->get('messenger');
    $cases = [
      // Shown, placed, the warning.
      ['2026-11-30 11:00', '2026-11-30 11:30', NULL],
      [
        '2026-11-30 11:00',
        '2026-11-30 12:30',
        'The delivery estimate changed while your order was being placed: it now ships on Tue 1 Dec 2026 and arrives between Thu 3 Dec 2026 and Mon 7 Dec 2026.',
      ],
      [
        '2026-11-30 12:30',
        '2026-11-30 14:30',
        'The delivery estimate of some items changed while your order was being placed. The order as a whole is promised as it was shown.',
      ],
    ];
    foreach ($cases as [$shown_at, $placed_at, $warning]) {
      $messenger->deleteAll();
      $cart = $this->createCart($this->store, [[$tee, '1'], [$lamp, '1']]);
      $shown = StoredPromises::resultSignature($this->calculator()->forOrder($cart, $this->at($shown_at)));
      $cart->setData(StoredPromises::SHOWN_KEY, $shown)->save();
      $order = $this->place($cart, $placed_at);
      $this->assertSame($warning === NULL ? [] : [$warning], array_map('strval', $messenger->messagesByType('warning')), $placed_at);
      $this->assertNull($order->getData(StoredPromises::SHOWN_KEY));
    }
  }

  /**
   * The order, each item and the cutoff it beat are stored at placement.
   */
  public function testStoredAtPlacement(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $lamp = $this->createVariation('NW-LAMP', [$this->store]);
    $order = $this->place($this->createCart($this->store, [[$tee, '1'], [$lamp, '1']]), '2026-11-30 13:59:30');
    [$tee_item, $lamp_item] = $order->getItems();

    $this->assertSame($this->at('2026-11-30 13:59:30')->getTimestamp(), (int) $order->getPlacedTime());
    $whole = StoredPromises::forOrder($order);
    $this->assertNotNull($whole);
    // The tee beat Acme's 14:00 cutoff, the lamp missed Northwind's noon:
    // complete on Tuesday.
    $this->assertSame('2026-12-01', (string) $whole->getShipDate());
    $this->assertSame('2026-12-03', (string) $whole->getDeliveryEarliest());
    $this->assertSame('2026-12-07', (string) $whole->getDeliveryLatest());
    $this->assertEquals($this->at('2026-12-01 12:00'), $whole->getDeadline());
    $this->assertFalse($whole->isBackordered());
    $this->assertSame('acme', $whole->getData()['policy']);
    $this->assertSame('America/Chicago', $whole->getData()['timezone']);

    $tee_promise = StoredPromises::forOrderItem($order, (int) $tee_item->id());
    $this->assertNotNull($tee_promise);
    $this->assertSame('2026-11-30', (string) $tee_promise->getShipDate());
    $this->assertEquals($this->at('2026-11-30 14:00'), $tee_promise->getDeadline());
    $this->assertSame('acme', $tee_promise->getData()['inputs']['calendar']);
    $lamp_promise = StoredPromises::forOrderItem($order, (int) $lamp_item->id());
    $this->assertNotNull($lamp_promise);
    $this->assertSame('2026-12-01', (string) $lamp_promise->getShipDate());
    $this->assertSame('northwind', $lamp_promise->getData()['inputs']['calendar']);
    $this->assertSame('12:00', $lamp_promise->getData()['inputs']['cutoff']);
    $this->assertCount(3, StoredPromises::all($order));
    $this->assertSame([], $this->logger->messages['commerce_delivery_promise'] ?? []);
  }

  /**
   * Nothing that happens later rewrites what the customer was told.
   */
  public function testNeverRewritten(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $order = $this->place($this->createCart($this->store, [[$tee, '1']]), '2026-11-30 10:00');
    $before = $order->get(StoredPromises::FIELD_NAME)->getValue();
    $this->assertSame('2026-11-30', $before[0]['ship_date']);

    // The policy changes completely, a day later.
    $policy = $this->loadPolicy();
    $policy->set('cutoff', '09:00')->set('handling_days', 5);
    $policy->set('transit', ['calendar' => NULL, 'min' => 9, 'max' => 9])->save();
    $this->freezeClock($this->at('2026-12-01 10:00')->getTimestamp());

    // Saved again, transitioned, even sent back to draft and placed again.
    $order->save();
    $order->set('state', 'draft')->save();
    $order->getState()->applyTransitionById('place');
    $order->save();
    $this->container->get('entity_type.manager')->getStorage('commerce_order')->resetCache();
    $order = Order::load($order->id());
    $this->assertSame($before, $order?->get(StoredPromises::FIELD_NAME)->getValue());
  }

  /**
   * The promise is worked out for the placed time, not for when it is saved.
   */
  public function testCalculatedForPlacedTime(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $order = $this->createCart($this->store, [[$tee, '1']]);
    // Placed a second before the 14:00 cutoff; the save finishes after it.
    $order->setPlacedTime($this->at('2026-11-30 13:59:59')->getTimestamp());
    $order = $this->place($order, '2026-11-30 14:00:30');
    $whole = StoredPromises::forOrder($order);
    $this->assertSame('2026-11-30', (string) $whole?->getShipDate());
    $this->assertEquals($this->at('2026-11-30 14:00'), $whole?->getDeadline());
    $this->assertSame($this->at('2026-11-30 13:59:59')->getTimestamp(), $whole?->getData()['placed']);
    $this->assertSame($this->at('2026-11-30 14:00:30')->getTimestamp(), $whole->getData()['calculated']);
  }

  /**
   * A copy of a placed order is promised afresh when it is placed.
   */
  public function testDuplicatedOrder(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $original = $this->place($this->createCart($this->store, [[$tee, '1']]), '2026-11-30 10:00');
    $before = $original->get(StoredPromises::FIELD_NAME)->getValue();

    // As a reorder or clone module would copy it.
    $copy = $original->createDuplicate();
    $items = [];
    foreach ($original->getItems() as $item) {
      $duplicate = $item->createDuplicate();
      $duplicate->save();
      $items[] = $duplicate;
    }
    $copy->set('order_items', $items)->set('state', 'draft')->set('placed', NULL)->set('order_number', NULL)->save();
    $copy = $this->place($copy, '2026-12-02 15:00');
    $this->assertSame('2026-12-03', (string) StoredPromises::forOrder($copy)?->getShipDate());
    $this->assertSame($this->at('2026-12-02 15:00')->getTimestamp(), StoredPromises::forOrder($copy)?->getData()['placed']);
    $this->assertCount(2, StoredPromises::all($copy));
    $this->assertSame((int) $items[0]->id(), StoredPromises::all($copy, DeliveryPromiseItem::SCOPE_ORDER_ITEM)[0]->getTargetId());

    // The original keeps its own.
    $original = Order::load($original->id());
    $this->assertSame($before, $original?->get(StoredPromises::FIELD_NAME)->getValue());

    // A copy placed when no promise can be made keeps none of the original's.
    $second = $original?->createDuplicate();
    $this->assertNotNull($second);
    $item = $items[0]->createDuplicate();
    $item->save();
    $second->set('order_items', [$item])->set('state', 'draft')->set('placed', NULL)->set('order_number', NULL)->save();
    $this->loadPolicy()->delete();
    $second = $this->place($second, '2026-12-02 15:00');
    $this->assertFalse(StoredPromises::hasPromise($second));
  }

  /**
   * A store without a policy stores nothing and logs nothing.
   */
  public function testNoPolicy(): void {
    $this->loadPolicy()->delete();
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $order = $this->place($this->createCart($this->store, [[$tee, '1']]), '2026-11-30 10:00');
    $this->assertSame('completed', $order->getState()->getId());
    $this->assertFalse(StoredPromises::hasPromise($order));
    $this->assertSame([], $this->logger->messages['commerce_delivery_promise'] ?? []);
  }

  /**
   * A promise problem never stops an order being placed; it is logged.
   */
  public function testFailuresNeverBlockPlacement(): void {
    $lamp = $this->createVariation('NW-LAMP', [$this->store]);
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['warehouses' => ['NW-' => ['calendar' => 'missing']]]);
    $order = $this->place($this->createCart($this->store, [[$lamp, '1']]), '2026-11-30 10:00');
    $this->assertSame('completed', $order->getState()->getId());
    $this->assertFalse(StoredPromises::hasPromise($order));
    $messages = $this->logger->messages['commerce_delivery_promise'] ?? [];
    $this->assertContains('Order ' . $order->id() . ' was placed without a delivery promise: incomplete.', $messages);

    // An exception from a subscriber, such as an ERP client.
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['fail' => TRUE]);
    $order = $this->place($this->createCart($this->store, [[$lamp, '1']]), '2026-11-30 10:00');
    $this->assertSame('completed', $order->getState()->getId());
    $this->assertFalse(StoredPromises::hasPromise($order));
    $messages = $this->logger->messages['commerce_delivery_promise'] ?? [];
    $this->assertContains('Order ' . $order->id() . ' was placed without a delivery promise because calculating it failed: RuntimeException: The made-up ERP is down.', $messages);
  }

  /**
   * Views can list, sort and filter orders by their stored promise.
   */
  public function testViewsData(): void {
    $data = $this->container->get('views.views_data')->get('commerce_order__delivery_promise');
    foreach (['scope', 'target_id', 'ship_date', 'delivery_earliest', 'delivery_latest', 'deadline', 'backordered'] as $column) {
      $this->assertArrayHasKey('delivery_promise_' . $column, $data, "Views knows the $column column.");
    }
    $this->assertArrayHasKey('filter', $data['delivery_promise_ship_date']);
    $this->assertArrayHasKey('sort', $data['delivery_promise_ship_date']);
  }

  /**
   * The stored promise cannot be edited through any API that checks access.
   */
  public function testNotEditable(): void {
    $admin = $this->createUser([], NULL, TRUE);
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $order = $this->place($this->createCart($this->store, [[$tee, '1']]), '2026-11-30 10:00');
    $field = $order->get(StoredPromises::FIELD_NAME);
    $this->assertFalse($field->access('edit', $admin));
    $this->assertTrue($field->access('view', $admin));
  }

}
