<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\DeliveryPromiseCalculator;
use Drupal\commerce_delivery_promise\Entity\PromisePolicy;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\commerce_store\Entity\StoreInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests which policy applies, and what a result depends on.
 */
#[CoversClass(DeliveryPromiseCalculator::class)]
#[CoversClass(PromisePolicy::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class PolicyResolutionTest extends DeliveryPromiseKernelTestBase {

  /**
   * The first enabled policy by weight that lists the store, or none, wins.
   */
  public function testResolution(): void {
    $calculator = $this->calculator();
    // Each call asks again; a closure keeps static analysis from assuming
    // the answer cannot change between calls.
    $resolve = static fn (StoreInterface $store): ?string => ($id = $calculator->resolvePolicy($store)?->id()) === NULL ? NULL : (string) $id;
    $this->assertNull($resolve($this->store));

    $other = $this->createStoreIn('America/Chicago', 'Northwind Goods', FALSE);
    $everyone = $this->createPolicy(['id' => 'everyone', 'weight' => 10]);
    $this->assertSame('everyone', $resolve($this->store));
    $this->assertSame('everyone', $resolve($other));

    // A policy for one store, tried first, applies to that store only.
    $this->createPolicy(['id' => 'northwind', 'weight' => 0, 'stores' => [$other->uuid()], 'cutoff' => '12:00']);
    $this->assertSame('everyone', $resolve($this->store));
    $this->assertSame('northwind', $resolve($other));

    // Disabled policies are skipped; equal weights go by machine name.
    $this->createPolicy(['id' => 'a_first', 'weight' => 10, 'status' => FALSE]);
    $this->assertSame('everyone', $resolve($this->store));
    $this->createPolicy(['id' => 'a_second', 'weight' => 10]);
    $this->assertSame('a_second', $resolve($this->store));

    // Saving a policy is seen at once, in the same request.
    $everyone->setWeight(-5)->save();
    $this->assertSame('everyone', $resolve($this->store));
    $everyone->delete();
    $this->assertSame('a_second', $resolve($this->store));
  }

  /**
   * A store without a policy, or a type the policy leaves out, gets nothing.
   */
  public function testNoPromise(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $result = $this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00'));
    $this->assertFalse($result->hasPromise());
    $this->assertSame(PromiseResult::REASON_NO_POLICY, $result->getReason());
    // Adding a policy must refresh what was rendered without one.
    $this->assertContains('config:commerce_delivery_promise_policy_list', $result->getCacheTags());

    ProductVariationType::create(['id' => 'gift_card', 'label' => 'Gift card', 'orderItemType' => 'default'])->save();
    $this->createPolicy(['variation_types' => ['default']]);
    $gift = $this->createVariation('ACME-GIFT', [$this->store], [], 'gift_card');
    $excluded = $this->calculator()->forPurchasable($gift, $this->store, '1', $this->at('2026-11-30 10:00'));
    $this->assertSame(PromiseResult::REASON_EXCLUDED, $excluded->getReason());
    $this->assertTrue($this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00'))->hasPromise());
  }

  /**
   * The store is picked as the add to cart form picks it.
   */
  public function testStoreSelection(): void {
    $this->createPolicy();
    $other = $this->createStoreIn('America/Chicago', 'Northwind Goods', FALSE);
    // Sold only in another store: that store's policy applies, though the
    // current store is the default one.
    $this->createPolicy(['id' => 'northwind', 'weight' => -1, 'stores' => [$other->uuid()], 'cutoff' => '12:00']);
    $single = $this->createVariation('NW-TEE', [$other]);
    $result = $this->calculator()->forPurchasable($single, NULL, '1', $this->at('2026-11-30 10:00'));
    $this->assertSame('northwind', $result->policy?->id());
    $this->assertSame('Mon 2026-11-30 12:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($result, 1)[0]);

    // Sold in two stores: the current (default) store decides, so the
    // result varies by it.
    $both = $this->createVariation('ACME-CAP', [$this->store, $other]);
    $result = $this->calculator()->forPurchasable($both, NULL, '1', $this->at('2026-11-30 10:00'));
    $this->assertSame('acme', $result->policy?->id());
    $this->assertContains('store', $result->getCacheContexts());

    // Not sold in the current store: no promise.
    $outlet = $this->createStoreIn('America/Chicago', 'Northwind Outlet', FALSE);
    $elsewhere = $this->createVariation('NW-CAP', [$other, $outlet]);
    $this->assertSame(PromiseResult::REASON_NO_POLICY, $this->calculator()->forPurchasable($elsewhere, NULL, '1', $this->at('2026-11-30 10:00'))->getReason());
  }

  /**
   * A result depends on everything it was calculated from.
   */
  public function testCacheability(): void {
    $this->createCalendar('carriers', 'America/Chicago');
    $policy = $this->createPolicy(['transit' => ['calendar' => 'carriers', 'min' => 1, 'max' => 2]]);
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $result = $this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00'));
    $tags = $result->getCacheTags();
    foreach ([
      'config:commerce_delivery_promise.policy.acme',
      'config:commerce_delivery_promise_policy_list',
      'config:business_calendar.business_calendar.acme',
      'config:business_calendar.business_calendar.carriers',
      'commerce_product_variation:' . $variation->id(),
      'commerce_store:' . $this->store->id(),
    ] as $tag) {
      $this->assertContains($tag, $tags);
    }
    // A result itself does not expire; what is rendered from it does.
    $this->assertSame(-1, $result->getCacheMaxAge());
    $this->assertSame($policy->id(), $result->policy?->id());
  }

}
