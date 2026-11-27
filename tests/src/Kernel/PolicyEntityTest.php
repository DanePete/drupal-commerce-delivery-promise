<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\Entity\PromisePolicy;
use Drupal\commerce_delivery_promise\Hook\RequirementsHooks;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests policies as configuration: dependencies, removals, the status report.
 */
#[CoversClass(PromisePolicy::class)]
#[CoversClass(RequirementsHooks::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class PolicyEntityTest extends DeliveryPromiseKernelTestBase {

  /**
   * Policies depend on their calendars and variation types.
   */
  public function testDependencies(): void {
    $this->createCalendar('carriers', 'America/Chicago');
    $this->createCalendar('couriers', 'America/Chicago');
    ProductVariationType::create(['id' => 'gift_card', 'label' => 'Gift card', 'orderItemType' => 'default'])->save();
    $policy = $this->createPolicy([
      'variation_types' => ['gift_card'],
      'transit' => ['calendar' => 'carriers', 'min' => 2, 'max' => 4],
      'shipping_methods' => [
        ['shipping_method' => '0e4b1e2c-7d3a-4f5b-8c6d-1a2b3c4d5e6f', 'calendar' => 'couriers', 'min' => 1, 'max' => 1],
      ],
    ]);
    $this->assertSame([
      'business_calendar.business_calendar.acme',
      'business_calendar.business_calendar.carriers',
      'business_calendar.business_calendar.couriers',
      'commerce_product.commerce_product_variation_type.gift_card',
    ], $policy->getDependencies()['config']);

    // A shipping method's own transit, falling back to the default calendar.
    $inputs = $policy->createInputs(new \DateTimeZone('America/Chicago'), '0e4b1e2c-7d3a-4f5b-8c6d-1a2b3c4d5e6f');
    $this->assertSame(1, $inputs->getTransitMin());
    $this->assertSame(1, $inputs->getTransitMax());
    $this->assertSame('couriers', $inputs->getEffectiveTransitCalendarId());
    $inputs = $policy->createInputs(new \DateTimeZone('America/Chicago'), 'another-method');
    $this->assertSame(2, $inputs->getTransitMin());
    $this->assertSame(4, $inputs->getTransitMax());
    $this->assertSame('carriers', $inputs->getEffectiveTransitCalendarId());

    $storage = \Drupal::entityTypeManager()->getStorage('commerce_delivery_promise_policy');
    $calendars = \Drupal::entityTypeManager()->getStorage('business_calendar');
    // Losing an optional calendar narrows the policy.
    $calendars->load('carriers')?->delete();
    $calendars->load('couriers')?->delete();
    $policy = $storage->load('acme');
    $this->assertInstanceOf(PromisePolicy::class, $policy);
    $this->assertNull($policy->getTransit()['calendar']);
    $this->assertNull($policy->getShippingMethodTransits()[0]['calendar']);
    // Losing every variation type it was limited to switches it off rather
    // than widening it to every product.
    ProductVariationType::load('gift_card')?->delete();
    $policy = $storage->load('acme');
    $this->assertInstanceOf(PromisePolicy::class, $policy);
    $this->assertFalse($policy->status());
    $this->assertSame([], $policy->getVariationTypes());
    // Losing the business calendar leaves nothing to promise from.
    $calendars->load('acme')?->delete();
    $this->assertNull($storage->load('acme'));
  }

  /**
   * The status report flags what silently stops promises.
   */
  public function testRequirements(): void {
    $hooks = $this->container->get(RequirementsHooks::class);
    $this->assertInstanceOf(RequirementsHooks::class, $hooks);
    $requirements = fn (): array => $hooks->runtime()['commerce_delivery_promise'];

    $report = $requirements();
    $this->assertSame(RequirementSeverity::Warning, $report['severity']);
    $this->assertStringContainsString('No delivery promise policy is enabled', (string) $report['description']['#items'][0]);

    $policy = $this->createPolicy();
    $report = $requirements();
    $this->assertSame(RequirementSeverity::OK, $report['severity']);
    $this->assertSame('1 enabled policy', (string) $report['value']);

    // Limited to another store, the store has no policy.
    $other = $this->createStoreIn('America/Chicago', 'Northwind Goods', FALSE);
    $policy->setStoreUuids([(string) $other->uuid()])->save();
    $report = $requirements();
    $this->assertSame(RequirementSeverity::Warning, $report['severity']);
    $this->assertSame('No enabled policy applies to the store Acme Outfitters, so it shows no promises.', (string) $report['description']['#items'][0]);
    $policy->setStoreUuids([])->save();

    // Transit for shipping methods, without Commerce Shipping installed.
    $policy->set('shipping_methods', [
      ['shipping_method' => '0e4b1e2c-7d3a-4f5b-8c6d-1a2b3c4d5e6f', 'calendar' => NULL, 'min' => 1, 'max' => 1],
    ])->save();
    $report = $requirements();
    $this->assertStringContainsString('Commerce Shipping is not installed', (string) $report['description']['#items'][0]);
    $policy->set('shipping_methods', [])->save();

    // Configuration written outside the form, and an unusable calendar.
    $this->config('commerce_delivery_promise.policy.acme')->set('cutoff', '25:00')->save();
    $calendar = $this->loadCalendar();
    for ($weekday = 1; $weekday <= 7; $weekday++) {
      $calendar->setHours($weekday, []);
    }
    $calendar->save();
    \Drupal::entityTypeManager()->getStorage('commerce_delivery_promise_policy')->resetCache();
    $report = $requirements();
    $this->assertSame(RequirementSeverity::Error, $report['severity']);
    $items = array_map('strval', $report['description']['#items']);
    $this->assertStringContainsString('cutoff: The cutoff must be a 24-hour time', $items[0]);
    $this->assertStringContainsString('cannot use business calendar', $items[1]);
  }

  /**
   * Changing what customers are promised is a restricted permission.
   */
  public function testPermissionIsRestricted(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertTrue($permissions['administer commerce delivery promise']['restrict access'] ?? FALSE);
  }

  /**
   * A store and calendar in different time zones are pointed out.
   */
  public function testTimeZoneWarning(): void {
    $hooks = $this->container->get(RequirementsHooks::class);
    $this->assertInstanceOf(RequirementsHooks::class, $hooks);
    $this->createPolicy();
    $this->assertSame(RequirementSeverity::OK, $hooks->runtime()['commerce_delivery_promise']['severity']);

    // The calendar imported with another zone than the store's.
    $this->loadCalendar()->set('timezone', 'America/New_York')->save();
    $report = $hooks->runtime()['commerce_delivery_promise'];
    $this->assertSame(RequirementSeverity::Warning, $report['severity']);
    $item = (string) $report['description']['#items'][0];
    $this->assertStringContainsString('Acme warehouse', $item);
    $this->assertStringContainsString('America/New_York', $item);
    $this->assertStringContainsString('Acme Outfitters (America/Chicago)', $item);
    $this->assertStringContainsString("store's clock", $item);

    // A policy limited to a store in the calendar's zone is fine.
    $east = $this->createStoreIn('America/New_York', 'Northwind East', FALSE);
    $this->loadPolicy()->setStoreUuids([(string) $east->uuid()])->save();
    $items = array_map('strval', $hooks->runtime()['commerce_delivery_promise']['description']['#items'] ?? []);
    $this->assertSame([], array_filter($items, static fn (string $item): bool => str_contains($item, 'America/New_York')));
  }

}
