<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\commerce_delivery_promise\Model\PromiseSegment;
use Drupal\commerce_delivery_promise_test\FrozenTime;
use Drupal\Core\Cache\Cache;
use Drupal\Tests\commerce_delivery_promise\Traits\PromiseFixturesTrait;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;

/**
 * Base class for the module's kernel tests.
 *
 * Sets up Commerce with a store in Chicago and a business calendar "acme"
 * of US federal holidays, open 09:00-17:00 on weekdays.
 */
abstract class DeliveryPromiseKernelTestBase extends OrderKernelTestBase {

  use PromiseFixturesTrait;

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'business_calendar',
    'commerce_delivery_promise',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->store->set('timezone', 'America/Chicago')->set('name', 'Acme Outfitters')->save();
    $this->createCalendar('acme', 'America/Chicago');
  }

  /**
   * Enables optional modules, or skips the test when one cannot be enabled.
   *
   * Commerce Shipping and Commerce Stock are optional integrations. They are
   * development requirements, but an environment may not be able to install
   * them: on Drupal 12 neither has a release that supports Commerce 4 yet.
   * A test that needs one is then skipped with the reason instead of
   * failing. Kernel tests do not resolve dependencies, so list every module
   * needed.
   *
   * @param list<string> $modules
   *   The modules, dependencies first.
   */
  protected function enableOptionalModules(array $modules): void {
    $list = $this->container->get('extension.list.module');
    foreach ($modules as $module) {
      if (!$list->exists($module)) {
        $this->markTestSkipped(sprintf('This integration test needs the %s module, which is not in the codebase. (Composer cannot install it on Drupal 12 until it has a release that supports Commerce 4.)', $module));
      }
      if (!empty($list->getAllAvailableInfo()[$module]['core_incompatible'])) {
        $this->markTestSkipped(sprintf('This integration test needs the %s module, which does not support Drupal %s yet.', $module, \Drupal::VERSION));
      }
    }
    $this->enableModules($modules);
  }

  /**
   * Stops the site's clock at a Unix timestamp.
   *
   * Needs the commerce_delivery_promise_test module. The tests are written
   * for dates around the end of November 2026, so the clock may move back
   * from the real time. A cache item invalidated before then expired a
   * second before the real time, which is after the stopped clock, and
   * would count as valid again; every cache is emptied so that none does.
   */
  protected function freezeClock(int $timestamp): void {
    FrozenTime::set($this->container->get('keyvalue'), $timestamp);
    foreach (Cache::getBins() as $bin) {
      $bin->deleteAll();
    }
    $this->container->get('entity.memory_cache')->deleteAll();
  }

  /**
   * Returns the calculator.
   */
  protected function calculator(): DeliveryPromiseCalculatorInterface {
    return $this->container->get('commerce_delivery_promise.calculator');
  }

  /**
   * Describes a result's segments, for readable assertions.
   *
   * @return list<string>
   *   One line per segment: "Mon 2026-11-30 14:00 > ship 2026-11-30,
   *   arrive 2026-12-02/2026-12-04", in the store's time zone.
   */
  protected function describe(PromiseResult $result, int $count = 3, string $timezone = 'America/Chicago'): array {
    $timeline = $result->getTimeline();
    $this->assertNotNull($timeline, 'There is a promise; reason: ' . $result->getReason());
    return array_map(static function (PromiseSegment $segment) use ($timezone): string {
      $line = $segment->deadline->setTimezone(new \DateTimeZone($timezone))->format('D Y-m-d H:i') . ' > ship ' . $segment->shipDate;
      if ($segment->hasDeliveryWindow()) {
        $line .= ', arrive ' . $segment->deliveryEarliest . '/' . $segment->deliveryLatest;
      }
      return $line . ($segment->backordered ? ', backordered' : '');
    }, array_slice($timeline->getSegments(), 0, $count));
  }

}
