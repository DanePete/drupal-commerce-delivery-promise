<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Functional;

use Drupal\commerce_delivery_promise\Drush\Commands\DeliveryPromiseCommands;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderType;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush commands against a real site.
 */
#[CoversClass(DeliveryPromiseCommands::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends DeliveryPromiseBrowserTestBase {

  use DrushTestTrait;

  /**
   * Places a cart at a frozen time, with the fulfillment workflow.
   */
  private function placeOrder(string $sku, string $at): OrderInterface {
    $variation = $this->createVariation($sku, [$this->store]);
    $order = $this->createCart($this->store, [[$variation, '1']]);
    $this->freeze($at);
    $order->getState()->applyTransitionById('place');
    $order->save();
    $order = Order::load($order->id());
    $this->assertInstanceOf(OrderInterface::class, $order);
    return $order;
  }

  /**
   * Explain, order and audit.
   */
  public function testCommands(): void {
    $this->createPolicy();
    $this->createVariation('ACME-TEE', [$this->store]);

    $this->drush('delivery-promise:explain', ['ACME-TEE'], ['at' => '2026-11-28 09:00', 'format' => 'json']);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertSame([
      'deadline' => 'Mon 2026-11-30 14:00 CST',
      'received' => 'Mon 2026-11-30',
      'ship' => 'Mon 2026-11-30',
      'earliest' => 'Wed 2026-12-02',
      'latest' => 'Fri 2026-12-04',
      'backordered' => 'no',
    ], $rows[0]);
    $this->assertStringContainsString('Policy: acme. Store: Acme Outfitters (America/Chicago).', $this->getErrorOutput());
    $this->assertStringContainsString('cutoff=14:00', $this->getErrorOutput());

    // Mistakes fail with a message, not a stack trace.
    $this->drush('delivery-promise:explain', ['NO-SUCH-SKU'], [], NULL, NULL, 1);
    $this->assertStringContainsString('There is no product variation with the ID or SKU NO-SUCH-SKU.', $this->getErrorOutput());
    $this->drush('delivery-promise:explain', ['ACME-TEE'], ['at' => 'tomorrow'], NULL, NULL, 1);
    $this->assertStringContainsString('Give --at as YYYY-MM-DD HH:MM', $this->getErrorOutput());

    // Orders placed with the fulfillment workflow, so they can ship late.
    $order_type = OrderType::load('default');
    $order_type?->setWorkflowId('order_fulfillment')->save();
    $late = $this->placeOrder('ACME-CAP', '2026-11-30 10:00');
    $overdue = $this->placeOrder('ACME-MUG', '2026-11-30 10:00');
    $this->placeOrder('ACME-HAT', '2026-12-02 09:00');
    // A canceled order will never ship, so it is not overdue.
    $canceled = $this->placeOrder('ACME-SOCK', '2026-11-30 10:00');
    $canceled->getState()->applyTransitionById('cancel');
    $canceled->save();

    $this->drush('delivery-promise:order', [(string) $late->id()], ['format' => 'json']);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertSame('order', $rows[0]['scope']);
    $this->assertSame('2026-11-30', $rows[0]['ship']);
    $this->assertSame('2026-11-30 14:00 CST', $rows[0]['deadline']);
    $this->assertSame('order_item', $rows[1]['scope']);

    // The first ships on Wednesday, two days late; the second has not
    // shipped by then; the third is due that day.
    $this->freeze('2026-12-02 16:00');
    $late->getState()->applyTransitionById('fulfill');
    $late->save();
    $this->drush('delivery-promise:audit', [], ['from' => '2026-11-01', 'to' => '2026-12-31', 'format' => 'json']);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertSame([
      [
        'order' => (string) $late->getOrderNumber(),
        'scope' => 'order',
        'promised' => '2026-11-30',
        'shipped' => '2026-12-02',
        'outcome' => 'late',
        'days' => '2',
      ],
      [
        'order' => (string) $overdue->getOrderNumber(),
        'scope' => 'order',
        'promised' => '2026-11-30',
        'shipped' => '',
        'outcome' => 'overdue',
        'days' => '2',
      ],
    ], $rows);
    $this->assertStringContainsString('0 on time, 0 early, 1 late, 1 overdue, 1 not due yet.', $this->getErrorOutput());
    // The column counts calendar days, and says so.
    $this->drush('delivery-promise:audit', [], ['from' => '2026-11-01', 'to' => '2026-12-31']);
    $this->assertStringContainsString('Calendar days late', $this->getOutput());
  }

  /**
   * The default range is in the store's days, not UTC's.
   *
   * At 20:00 in Chicago it is already the next day in UTC; an order placed
   * on the first day of the store's 30 is still in the default range.
   */
  public function testAuditDefaultRangeInStoreTime(): void {
    $this->createPolicy();
    OrderType::load('default')?->setWorkflowId('order_fulfillment')->save();
    $order = $this->placeOrder('ACME-CAP', '2026-11-02 10:00');

    $this->freeze('2026-12-02 20:00');
    $this->drush('delivery-promise:audit', [], ['format' => 'json']);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertSame([(string) $order->getOrderNumber()], array_column($rows, 'order'));
    $this->assertStringContainsString('2026-11-02 to 2026-12-02:', $this->getErrorOutput());
  }

  /**
   * An order completed by being placed has no record of when it shipped.
   *
   * Commerce's default workflow goes from draft straight to completed, so the
   * completed time is the placed time and says nothing about shipping.
   */
  public function testAuditWithoutShippingRecord(): void {
    $this->createPolicy();
    $order = $this->placeOrder('ACME-CAP', '2026-11-30 10:00');
    $this->assertSame('completed', $order->getState()->getId());

    $this->freeze('2026-12-04 16:00');
    $this->drush('delivery-promise:audit', [], [
      'from' => '2026-11-01',
      'to' => '2026-12-31',
      'all' => NULL,
      'format' => 'json',
    ]);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertSame([
      [
        'order' => (string) $order->getOrderNumber(),
        'scope' => 'order',
        'promised' => '2026-11-30',
        'shipped' => '',
        'outcome' => 'no shipping record',
        'days' => '',
      ],
    ], $rows);
    $error = $this->getErrorOutput();
    $this->assertStringContainsString('0 on time, 0 early, 0 late, 0 overdue, 0 not due yet, 1 without a shipping record.', $error);
    $this->assertStringContainsString('1 order cannot be audited: its order workflow completes it when it is placed', $error);
  }

}
