<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\EventSubscriber\ShippingRatesSubscriber;
use Drupal\commerce_delivery_promise\Hook\DeliveryPromiseHooks;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_shipping\Entity\Shipment;
use Drupal\commerce_shipping\Entity\ShipmentInterface;
use Drupal\commerce_shipping\Entity\ShippingMethod;
use Drupal\commerce_shipping\Entity\ShippingMethodInterface;
use Drupal\commerce_shipping\Event\ShippingEvents;
use Drupal\commerce_shipping\Event\ShippingRatesEvent;
use Drupal\commerce_shipping\ShipmentItem;
use Drupal\commerce_shipping\ShippingRate;
use Drupal\commerce_shipping\ShippingService;
use Drupal\physical\Weight;
use Drupal\profile\Entity\Profile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Commerce Shipping integration: per-method transit, shipments.
 *
 * Every other kernel test runs without Commerce Shipping, which proves the
 * module works without it.
 */
#[CoversClass(ShippingRatesSubscriber::class)]
#[CoversClass(DeliveryPromiseHooks::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class ShippingIntegrationTest extends ShippingPromiseKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['commerce_delivery_promise_test'];

  /**
   * The ground shipping method: the policy's default transit, 3-5 days.
   */
  private ShippingMethodInterface $ground;

  /**
   * The express shipping method: its own transit, next day.
   */
  private ShippingMethodInterface $express;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->ground = $this->createMethod('Ground', '5');
    $this->express = $this->createMethod('Express', '20');
    $this->createPolicy([
      'transit' => ['calendar' => NULL, 'min' => 3, 'max' => 5],
      'shipping_methods' => [
        ['shipping_method' => $this->express->uuid(), 'calendar' => NULL, 'min' => 1, 'max' => 1],
      ],
    ]);
  }

  /**
   * Creates a flat rate shipping method.
   */
  private function createMethod(string $name, string $amount): ShippingMethodInterface {
    $method = ShippingMethod::create([
      'stores' => $this->store->id(),
      'name' => $name,
      'plugin' => [
        'target_plugin_id' => 'flat_rate',
        'target_plugin_configuration' => [
          'rate_label' => $name,
          'rate_amount' => ['number' => $amount, 'currency_code' => 'USD'],
        ],
      ],
      'status' => TRUE,
    ]);
    $method->save();
    return $method;
  }

  /**
   * Creates an order whose items each ship in their own shipment.
   *
   * @param list<array{0: \Drupal\commerce_shipping\Entity\ShippingMethodInterface, 1: string}> $lines
   *   The shipping method and SKU of each line.
   */
  private function createShippedCart(array $lines): OrderInterface {
    $profile = Profile::create([
      'type' => 'customer',
      'address' => [
        'country_code' => 'US',
        'administrative_area' => 'WI',
        'locality' => 'Springfield',
        'postal_code' => '53597',
        'address_line1' => '2 Example Road',
        'given_name' => 'Northwind',
        'family_name' => 'Traders',
      ],
    ]);
    $profile->save();
    $variations = [];
    foreach ($lines as [, $sku]) {
      $variations[] = [$this->createVariation($sku, [$this->store], ['weight' => new Weight('1', 'kg')]), '1'];
    }
    $order = $this->createCart($this->store, $variations);
    $shipments = [];
    foreach ($order->getItems() as $index => $item) {
      $shipment = Shipment::create([
        'type' => 'default',
        'order_id' => $order->id(),
        'title' => 'Shipment ' . ($index + 1),
        'shipping_method' => $lines[$index][0],
        'shipping_service' => 'default',
        'shipping_profile' => $profile,
        'items' => [
          new ShipmentItem([
            'order_item_id' => $item->id(),
            'title' => $item->label(),
            'quantity' => 1,
            'weight' => new Weight('1', 'kg'),
            'declared_value' => new Price('12', 'USD'),
          ]),
        ],
        'amount' => new Price('5', 'USD'),
        'state' => 'draft',
      ]);
      $shipment->save();
      $shipments[] = $shipment;
    }
    $order->set('shipments', $shipments)->save();
    return $order;
  }

  /**
   * Each shipment is promised with its own method; the order with the slower.
   */
  public function testShipments(): void {
    $order = $this->createShippedCart([[$this->express, 'ACME-TEE'], [$this->ground, 'ACME-BOOT']]);
    $calculator = $this->container->get('commerce_delivery_promise.calculator');
    $result = $calculator->forOrder($order, $this->at('2026-11-30 10:00'));
    $shipments = $order->get('shipments')->referencedEntities();
    $this->assertSame(['shipment:' . $shipments[0]->id(), 'shipment:' . $shipments[1]->id()], array_keys($result->getChildren()));

    $express = $result->getChild('shipment:' . $shipments[0]->id())?->getTimeline()?->current();
    $ground = $result->getChild('shipment:' . $shipments[1]->id())?->getTimeline()?->current();
    $whole = $result->getTimeline()?->current();
    $this->assertSame('2026-12-01/2026-12-01', $express?->deliveryEarliest . '/' . $express?->deliveryLatest);
    $this->assertSame('2026-12-03/2026-12-07', $ground?->deliveryEarliest . '/' . $ground?->deliveryLatest);
    $this->assertSame('2026-12-03/2026-12-07', $whole?->deliveryEarliest . '/' . $whole?->deliveryLatest);
    $this->assertContains('commerce_shipping_method:' . $this->express->id(), $result->getCacheTags());

    // Estimating the express shipment as if it went by ground.
    $as_ground = $calculator->forShipment($shipments[0], $this->at('2026-11-30 10:00'), $this->ground)->getTimeline()?->current();
    $this->assertSame('2026-12-03', (string) $as_ground?->deliveryEarliest);
    $this->expectException(\InvalidArgumentException::class);
    $calculator->forShipment($order, $this->at('2026-11-30 10:00'));
  }

  /**
   * Each shipping option in checkout carries its own estimate.
   */
  public function testRateEstimates(): void {
    $this->freezeClock($this->at('2026-11-30 10:00')->getTimestamp());
    $order = $this->createShippedCart([[$this->ground, 'ACME-TEE']]);
    $shipment = $order->get('shipments')->entity;
    $this->assertInstanceOf(ShipmentInterface::class, $shipment);
    $rates = $this->container->get('commerce_shipping.shipment_manager')->calculateRates($shipment);
    $descriptions = [];
    foreach ($rates as $rate) {
      $descriptions[$rate->getService()->getLabel()] = $rate->getDescription();
    }
    ksort($descriptions);
    $this->assertSame([
      'Express' => 'Arrives Tue 1 Dec.',
      'Ground' => 'Arrives Thu 3 Dec – Mon 7 Dec.',
    ], $descriptions);

    // Switched off in the policy.
    $policy = $this->loadPolicy();
    $display = $policy->get('display');
    $display['rate_estimates'] = FALSE;
    $policy->set('display', $display)->save();
    foreach ($this->container->get('commerce_shipping.shipment_manager')->calculateRates($shipment) as $rate) {
      $this->assertSame('', $rate->getDescription());
    }
  }

  /**
   * A rate seen more than once carries the estimate once.
   *
   * A carrier plugin that keeps the rates it fetched, to spare its API,
   * hands the same objects back each time Commerce Shipping asks, and a
   * checkout request asks more than once (the form, its validation, AJAX).
   * A plugin may also list one rate object twice.
   */
  public function testRateEstimateOnce(): void {
    $this->freezeClock($this->at('2026-11-30 10:00')->getTimestamp());
    $order = $this->createShippedCart([[$this->ground, 'ACME-TEE']]);
    $shipment = $order->get('shipments')->entity;
    $this->assertInstanceOf(ShipmentInterface::class, $shipment);
    $rate = new ShippingRate([
      'shipping_method_id' => $this->ground->id(),
      'service' => new ShippingService('default', 'Ground'),
      'amount' => new Price('5', 'USD'),
      'description' => 'Signature required.',
    ]);
    $dispatcher = $this->container->get('event_dispatcher');
    foreach ([[$rate], [$rate], [$rate, $rate]] as $rates) {
      $dispatcher->dispatch(new ShippingRatesEvent($rates, $this->ground, $shipment), ShippingEvents::SHIPPING_RATES);
      $this->assertSame('Signature required. Arrives Thu 3 Dec – Mon 7 Dec.', $rate->getDescription());
    }

    // A new estimate replaces the old one rather than being added to it.
    $this->freezeClock($this->at('2026-11-30 15:00')->getTimestamp());
    $dispatcher->dispatch(new ShippingRatesEvent([$rate], $this->ground, $shipment), ShippingEvents::SHIPPING_RATES);
    $this->assertSame('Signature required. Arrives Fri 4 Dec – Tue 8 Dec.', $rate->getDescription());

    // Estimates switched off: the plugin's own description is left.
    $policy = $this->loadPolicy();
    $display = $policy->get('display');
    $display['rate_estimates'] = FALSE;
    $policy->set('display', $display)->save();
    $dispatcher->dispatch(new ShippingRatesEvent([$rate], $this->ground, $shipment), ShippingEvents::SHIPPING_RATES);
    $this->assertSame('Signature required.', $rate->getDescription());
  }

  /**
   * Placement stores each shipment's promise, shown with the shipment.
   */
  public function testStoredShipmentPromise(): void {
    $order = $this->createShippedCart([[$this->express, 'ACME-TEE'], [$this->ground, 'ACME-BOOT']]);
    $this->freezeClock($this->at('2026-11-30 10:00')->getTimestamp());
    $order->getState()->applyTransitionById('place');
    $order->save();
    $order = Order::load($order->id());
    $this->assertInstanceOf(OrderInterface::class, $order);
    $shipments = $order->get('shipments')->referencedEntities();
    $this->assertSame('2026-12-01', (string) StoredPromises::forShipment($order, (int) $shipments[0]->id())?->getDeliveryLatest());
    $this->assertSame('2026-12-07', (string) StoredPromises::forShipment($order, (int) $shipments[1]->id())?->getDeliveryLatest());
    $this->assertSame('2026-12-07', (string) StoredPromises::forOrder($order)?->getDeliveryLatest());
    // One order scope, two shipments and their two items.
    $this->assertCount(5, StoredPromises::all($order));

    // The shipment display, as order receipts and the customer's order page
    // show it, reads what was stored.
    $build = $this->container->get('entity_type.manager')->getViewBuilder('commerce_shipment')->view($shipments[0], 'user');
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('Promised to ship on Mon 30 Nov 2026.', $html);
    $this->assertStringContainsString('Promised to arrive on Tue 1 Dec 2026.', $html);
  }

  /**
   * An item split across shipments is stored once, as its later half.
   */
  public function testSplitItemStoredOnce(): void {
    $order = $this->createShippedCart([[$this->express, 'ACME-TEE']]);
    $item = $order->getItems()[0];
    $item->setQuantity('2')->save();
    $express = $order->get('shipments')->entity;
    $this->assertInstanceOf(ShipmentInterface::class, $express);
    $ground = Shipment::create([
      'type' => 'default',
      'order_id' => $order->id(),
      'title' => 'Shipment 2',
      'shipping_method' => $this->ground,
      'shipping_service' => 'default',
      'shipping_profile' => $express->getShippingProfile(),
      'items' => [
        new ShipmentItem([
          'order_item_id' => $item->id(),
          'title' => $item->label(),
          'quantity' => 1,
          'weight' => new Weight('1', 'kg'),
          'declared_value' => new Price('12', 'USD'),
        ]),
      ],
      'amount' => new Price('5', 'USD'),
      'state' => 'draft',
    ]);
    $ground->save();
    $order->set('shipments', [$express, $ground])->save();

    $this->freezeClock($this->at('2026-11-30 10:00')->getTimestamp());
    $order->getState()->applyTransitionById('place');
    $order->save();
    $order = Order::load($order->id());
    $this->assertInstanceOf(OrderInterface::class, $order);

    $this->assertSame('2026-12-01', (string) StoredPromises::forShipment($order, (int) $express->id())?->getDeliveryLatest());
    $this->assertSame('2026-12-07', (string) StoredPromises::forShipment($order, (int) $ground->id())?->getDeliveryLatest());
    // Half of the item arrives by Tuesday, all of it by the next Monday.
    $stored = StoredPromises::forOrderItem($order, (int) $item->id());
    $this->assertSame('2026-11-30', (string) $stored?->getShipDate());
    $this->assertSame('2026-12-03/2026-12-07', $stored?->getDeliveryEarliest() . '/' . $stored?->getDeliveryLatest());
    $this->assertSame([(int) $express->id(), (int) $ground->id()], $stored?->getData()['shipments']);
    $this->assertCount(1, StoredPromises::all($order, 'order_item'));
    $this->assertCount(4, StoredPromises::all($order));
  }

}
