<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\DeliveryPromiseCalculator;
use Drupal\commerce_delivery_promise_test\EventSubscriber\WarehouseSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks the calculator against performance budgets at realistic scale.
 *
 * The budgets are generous multiples of what was measured on the testbed
 * (recorded in the best-in-class report), so they catch an algorithmic
 * regression, such as a calendar lookup per day per line, without failing
 * on a slow CI runner.
 */
#[CoversClass(DeliveryPromiseCalculator::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class PerformanceTest extends DeliveryPromiseKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['commerce_delivery_promise_test'];

  /**
   * A product page's promise, and a 50-line cart from three warehouses.
   */
  public function testBudgets(): void {
    $this->createPolicy();
    $this->createCalendar('northwind', 'America/Chicago');
    $this->createCalendar('london', 'Europe/London', 'uk_england_wales');
    \Drupal::state()->set(WarehouseSubscriber::STATE, [
      'warehouses' => [
        'NW-' => ['calendar' => 'northwind', 'cutoff' => '12:00'],
        'UK-' => ['calendar' => 'london', 'timezone' => 'Europe/London', 'cutoff' => '15:30', 'handling' => 1],
      ],
    ]);
    $at = $this->at('2026-11-30 10:00');
    $calculator = $this->calculator();

    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    // Warm the calendar caches as a running site has them.
    $calculator->forPurchasable($variation, $this->store, '1', $at);
    $start = hrtime(TRUE);
    for ($i = 0; $i < 100; $i++) {
      $calculator->forPurchasable($variation, $this->store, '1', $at);
    }
    $per_product = (hrtime(TRUE) - $start) / 1e6 / 100;
    $this->assertLessThan(20, $per_product, sprintf('One product promise took %.2f ms.', $per_product));

    $lines = [];
    foreach (['ACME-', 'NW-', 'UK-'] as $prefix) {
      for ($i = 0; $i < 17; $i++) {
        $lines[] = [$this->createVariation($prefix . $i, [$this->store]), '1'];
      }
    }
    $cart = $this->createCart($this->store, array_slice($lines, 0, 50));
    $calculator->forOrder($cart, $at);
    $start = hrtime(TRUE);
    $result = $calculator->forOrder($cart, $at);
    $per_cart = (hrtime(TRUE) - $start) / 1e6;
    $this->assertTrue($result->hasPromise());
    $this->assertCount(50, $result->getChildren());
    $this->assertLessThan(1000, $per_cart, sprintf('A 50-line cart took %.1f ms.', $per_cart));
  }

}
