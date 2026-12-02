<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\DeliveryPromiseCalculator;
use Drupal\commerce_delivery_promise\Engine\TimelineBuilder;
use Drupal\commerce_delivery_promise\Model\PromiseContext;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\commerce_delivery_promise\Plugin\Commerce\EntityTrait\LeadTime;
use Drupal\commerce_delivery_promise_test\EventSubscriber\WarehouseSubscriber;
use Drupal\Tests\commerce_delivery_promise\Traits\CollectingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests promises over many real calendar situations.
 *
 * The fixture is a store in Chicago with a calendar of US federal holidays,
 * open 09:00-17:00 on weekdays, a 14:00 cutoff and two to four business days
 * in transit, unless a test changes it. In 2026 Thanksgiving is Thursday
 * 26 November and Christmas Day Friday 25 December; New Year's Day 2027 is
 * a Friday. Clocks change in Chicago on 8 March and 1 November 2026, and in
 * London on 29 March and 25 October 2026.
 */
#[CoversClass(DeliveryPromiseCalculator::class)]
#[CoversClass(TimelineBuilder::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class CalculatorScenariosTest extends DeliveryPromiseKernelTestBase {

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
  }

  /**
   * Before, at and after the cutoff, and at weekends.
   */
  public function testCutoffAndWeekend(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $calculator = $this->calculator();

    // Monday morning: ships today, two to four business days in transit.
    $this->assertSame([
      'Mon 2026-11-30 14:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04',
      'Tue 2026-12-01 14:00 > ship 2026-12-01, arrive 2026-12-03/2026-12-07',
      'Wed 2026-12-02 14:00 > ship 2026-12-02, arrive 2026-12-04/2026-12-08',
    ], $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00'))));

    // One second before the cutoff still makes it; the cutoff itself does
    // not.
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 13:59:59')), 1)[0]);
    $this->assertSame('Tue 2026-12-01 14:00 > ship 2026-12-01, arrive 2026-12-03/2026-12-07', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 14:00')), 1)[0]);

    // Saturday waits for Monday's cutoff.
    $saturday = $calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-11-28 11:00'));
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($saturday, 1)[0]);
    $this->assertSame(51 * 3600, $saturday->getTimeline()?->secondsUntilChange($this->at('2026-11-28 11:00')->getTimestamp()));
  }

  /**
   * Holidays skip days, and a short day moves the cutoff to closing time.
   */
  public function testHolidaysAndShortDays(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $calculator = $this->calculator();

    // After Wednesday's cutoff, Thanksgiving is skipped; the window skips
    // the weekend.
    $this->assertSame([
      'Fri 2026-11-27 14:00 > ship 2026-11-27, arrive 2026-12-01/2026-12-03',
      'Mon 2026-11-30 14:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04',
    ], $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-11-25 15:00')), 2));

    // After Christmas Eve's cutoff, Christmas Day is skipped, and New
    // Year's Day stretches the window.
    $this->assertSame('Mon 2026-12-28 14:00 > ship 2026-12-28, arrive 2026-12-30/2027-01-04', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-12-24 15:00')), 1)[0]);

    // Christmas Eve closes at noon: the 14:00 cutoff moves to 12:00.
    $calendar = $this->loadCalendar();
    $this->addDay($calendar, '2026-12-24', '09:00-12:00');
    $this->assertSame('Thu 2026-12-24 12:00 > ship 2026-12-24, arrive 2026-12-29/2026-12-31', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-12-24 11:00')), 1)[0]);
    $this->assertSame('Mon 2026-12-28 14:00 > ship 2026-12-28, arrive 2026-12-30/2027-01-04', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-12-24 12:00')), 1)[0]);

    // Without clamping, the cutoff stays at 14:00 even though nobody is
    // there to ship.
    $policy = $this->loadPolicy();
    $policy->set('clamp_to_closing', FALSE)->save();
    $this->assertSame('Thu 2026-12-24 14:00 > ship 2026-12-24, arrive 2026-12-29/2026-12-31', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-12-24 12:00')), 1)[0]);

    // A one-off closure, such as a stocktake, is skipped like a holiday.
    $this->addDay($calendar, '2026-12-01');
    $this->assertSame('Wed 2026-12-02 14:00 > ship 2026-12-02, arrive 2026-12-04/2026-12-08', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 15:00')), 1)[0]);
  }

  /**
   * A floating holiday falls on its own weekday every year.
   *
   * Regression test for a bug seen in the field: a holiday stored as a
   * month and day fires on that month-day the next year, so a promise
   * skipped the wrong day. Thanksgiving is 26 November 2026 and
   * 25 November 2027.
   */
  public function testFloatingHolidayEachYear(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $calculator = $this->calculator();
    $this->assertSame('Fri 2026-11-27 14:00 > ship 2026-11-27, arrive 2026-12-01/2026-12-03', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2026-11-26 10:00')), 1)[0]);
    $this->assertSame('Fri 2027-11-26 14:00 > ship 2027-11-26, arrive 2027-11-30/2027-12-02', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2027-11-24 15:00')), 1)[0]);
    $this->assertSame('Fri 2027-11-26 14:00 > ship 2027-11-26, arrive 2027-11-30/2027-12-02', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2027-11-25 10:00')), 1)[0]);
    // 26 November 2027 is an ordinary Friday.
    $this->assertSame('Fri 2027-11-26 14:00 > ship 2027-11-26, arrive 2027-11-30/2027-12-02', $this->describe($calculator->forPurchasable($variation, $this->store, '1', $this->at('2027-11-26 10:00')), 1)[0]);
  }

  /**
   * Handling time, lead time and backorders add business days.
   */
  public function testHandlingLeadAndBackorder(): void {
    $this->installLeadTimeTrait();
    $calculator = $this->calculator();
    $monday = $this->at('2026-11-30 10:00');

    $plain = $this->createVariation('ACME-TEE', [$this->store]);
    $made = $this->createVariation('ACME-SADDLE', [$this->store], [LeadTime::LEAD_FIELD => 3]);
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-12-03, arrive 2026-12-07/2026-12-09', $this->describe($calculator->forPurchasable($made, $this->store, '1', $monday), 1)[0]);

    $policy = $this->loadPolicy();
    $policy->set('handling_days', 1)->save();
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-12-01, arrive 2026-12-03/2026-12-07', $this->describe($calculator->forPurchasable($plain, $this->store, '1', $monday), 1)[0]);
    $policy->set('handling_days', 0)->save();

    // The made-up ERP says these are backordered.
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['warehouses' => ['ACME-' => ['backordered' => TRUE]]]);
    $own = $this->createVariation('ACME-BOOT', [$this->store], [LeadTime::BACKORDER_FIELD => 5]);
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-12-07, arrive 2026-12-09/2026-12-11, backordered', $this->describe($calculator->forPurchasable($own, $this->store, '1', $monday), 1)[0]);

    // No backorder time anywhere: no promise, rather than a wrong one.
    $result = $calculator->forPurchasable($plain, $this->store, '1', $monday);
    $this->assertFalse($result->hasPromise());
    $this->assertSame('backorder_unknown', $result->getReason());

    // The policy's default applies when the product has none.
    $policy->set('backorder_days', 10)->save();
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-12-14, arrive 2026-12-16/2026-12-18, backordered', $this->describe($calculator->forPurchasable($plain, $this->store, '1', $monday), 1)[0]);
    // Lead and backorder time add up.
    $both = $this->createVariation('ACME-CHAIR', [$this->store], [
      LeadTime::LEAD_FIELD => 2,
      LeadTime::BACKORDER_FIELD => 1,
    ]);
    $this->assertSame('Mon 2026-11-30 14:00 > ship 2026-12-03, arrive 2026-12-07/2026-12-09, backordered', $this->describe($calculator->forPurchasable($both, $this->store, '1', $monday), 1)[0]);
  }

  /**
   * Stores in other time zones read the cutoff and "today" in their own.
   */
  public function testStoreTimeZones(): void {
    $tokyo = $this->createStoreIn('Asia/Tokyo', 'Northwind Tokyo', FALSE);
    $this->createCalendar('tokyo', 'Asia/Tokyo');
    $this->createPolicy([
      'id' => 'tokyo',
      'label' => 'Tokyo',
      'calendar' => 'tokyo',
      'stores' => [$tokyo->uuid()],
      'weight' => -1,
    ]);
    $variation = $this->createVariation('NW-TEE', [$this->store, $tokyo]);
    $instant = new \DateTimeImmutable('2026-11-30 23:30', new \DateTimeZone('UTC'));

    // 23:30 UTC on Monday is 08:30 on Tuesday in Tokyo, before its cutoff,
    // and 17:30 on Monday in Chicago, after its cutoff.
    $this->assertSame('Tue 2026-12-01 14:00 > ship 2026-12-01, arrive 2026-12-03/2026-12-07', $this->describe($this->calculator()->forPurchasable($variation, $tokyo, '1', $instant), 1, 'Asia/Tokyo')[0]);
    $this->assertSame('Tue 2026-12-01 14:00 > ship 2026-12-01, arrive 2026-12-03/2026-12-07', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $instant), 1)[0]);
    $tokyo_deadline = $this->calculator()->forPurchasable($variation, $tokyo, '1', $instant)->getTimeline()?->current()->deadline;
    $this->assertSame('2026-12-01T05:00:00+00:00', $tokyo_deadline?->setTimezone(new \DateTimeZone('UTC'))->format('c'));
  }

  /**
   * A calendar set to another time zone never moves the store's cutoff.
   *
   * The US preset imported with the time zone it suggests, New York, for a
   * store in Los Angeles. Its closing time, 17:00, is read on the store's
   * clock like the cutoff, so a 15:00 cutoff stays 15:00 there, and only a
   * day the calendar closes early moves it.
   */
  public function testStoreAndCalendarInDifferentZones(): void {
    $west = $this->createStoreIn('America/Los_Angeles', 'Northwind West', FALSE);
    $calendar = \Drupal::service('business_calendar.preset_repository')->createCalendar('us_federal', 'west', ['label' => 'Northwind West']);
    $calendar->save();
    $this->assertSame('America/New_York', $calendar->getTimezoneId());
    $this->addDay($calendar, '2026-12-24', '09:00-12:00');
    $this->createPolicy([
      'id' => 'west',
      'label' => 'West',
      'calendar' => 'west',
      'cutoff' => '15:00',
      'stores' => [$west->uuid()],
      'weight' => -1,
    ]);
    $variation = $this->createVariation('NW-TEE', [$west]);
    $at = fn (string $time): \DateTimeImmutable => $this->at($time, 'America/Los_Angeles');

    $this->assertSame('Mon 2026-11-30 15:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($this->calculator()->forPurchasable($variation, $west, '1', $at('2026-11-30 10:00')), 1, 'America/Los_Angeles')[0]);
    // A minute before the store's cutoff, after 17:00 in New York.
    $this->assertSame('Mon 2026-11-30 15:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($this->calculator()->forPurchasable($variation, $west, '1', $at('2026-11-30 14:59')), 1, 'America/Los_Angeles')[0]);
    // Christmas Eve closes at noon on the calendar: noon on the store's clock.
    $this->assertSame('Thu 2026-12-24 12:00 > ship 2026-12-24, arrive 2026-12-29/2026-12-31', $this->describe($this->calculator()->forPurchasable($variation, $west, '1', $at('2026-12-24 08:00')), 1, 'America/Los_Angeles')[0]);
  }

  /**
   * A subscriber that throws withholds the promise on display, and only then.
   */
  public function testSubscriberErrors(): void {
    $logger = new CollectingLogger();
    \Drupal::service('logger.factory')->addLogger($logger);
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['fail' => TRUE]);
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $other = $this->createVariation('ACME-CAP', [$this->store]);

    $result = $this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00'));
    $this->assertFalse($result->hasPromise());
    $this->assertSame(PromiseResult::REASON_SUBSCRIBER, $result->getReason());
    $this->assertContains(WarehouseSubscriber::TAG, $result->getCacheTags(), 'Fixing the subscriber\'s data refreshes the page.');
    $this->calculator()->forPurchasable($other, $this->store, '1', $this->at('2026-11-30 10:00'));
    $messages = $logger->messages['commerce_delivery_promise'] ?? [];
    $this->assertCount(1, $messages, 'Logged once per request.');
    $this->assertStringContainsString('RuntimeException: The made-up ERP is down.', $messages[0]);

    // A placement has to know: OrderPlacementSubscriber logs and stores none.
    $this->expectException(\RuntimeException::class);
    $this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00'), NULL, PromiseContext::PURPOSE_PLACEMENT);
  }

  /**
   * A store with no usable time zone gets the site's, not the user's.
   */
  public function testStoreWithoutTimeZone(): void {
    $this->config('system.date')->set('timezone.default', 'America/Chicago')->save();
    // The current user's own time zone, which Drupal makes PHP's default.
    date_default_timezone_set('Asia/Tokyo');
    $this->store->set('timezone', '')->save();
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $result = $this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00'));
    $this->assertSame('America/Chicago', $result->getTimeline()?->timezone->getName());
  }

  /**
   * Countdowns across a daylight saving change count real seconds.
   */
  public function testDaylightSavingChicago(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    // Saturday 15:00 CST to Monday 14:00 CDT: 47 hours on the wall, 46 real.
    $spring = $this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-03-07 15:00'));
    $this->assertSame('Mon 2026-03-09 14:00 > ship 2026-03-09, arrive 2026-03-11/2026-03-13', $this->describe($spring, 1)[0]);
    $this->assertSame(46 * 3600, $spring->getTimeline()?->secondsUntilChange($this->at('2026-03-07 15:00')->getTimestamp()));
    // Saturday 15:00 CDT to Monday 14:00 CST: 47 hours on the wall, 48 real.
    $fall = $this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-10-31 15:00'));
    $this->assertSame('Mon 2026-11-02 14:00 > ship 2026-11-02, arrive 2026-11-04/2026-11-06', $this->describe($fall, 1)[0]);
    $this->assertSame(48 * 3600, $fall->getTimeline()?->secondsUntilChange($this->at('2026-10-31 15:00')->getTimestamp()));
  }

  /**
   * A cutoff in the hour that does not exist, or happens twice, in London.
   */
  public function testDaylightSavingLondon(): void {
    $london = $this->createStoreIn('Europe/London', 'Northwind London', FALSE);
    $this->createCalendar('london', 'Europe/London', 'uk_england_wales', [7 => '00:00-24:00']);
    $this->createPolicy([
      'id' => 'london',
      'label' => 'London',
      'calendar' => 'london',
      'cutoff' => '01:30',
      'clamp_to_closing' => FALSE,
      'stores' => [$london->uuid()],
      'weight' => -1,
    ]);
    $variation = $this->createVariation('NW-MUG', [$london]);
    $utc = new \DateTimeZone('UTC');

    // 01:30 on 29 March 2026 does not exist: clocks jump from 01:00 to
    // 02:00, and Business Calendar places a missing time at the instant they
    // change, so the cutoff passes at 02:00 BST.
    $spring = $this->calculator()->forPurchasable($variation, $london, '1', $this->at('2026-03-28 12:00', 'Europe/London'))->getTimeline();
    $this->assertNotNull($spring);
    $this->assertSame('2026-03-29T01:00:00+00:00', $spring->current()->deadline->setTimezone($utc)->format('c'));
    $this->assertSame('2026-03-29', (string) $spring->current()->shipDate);
    // 01:30 on 25 October 2026 happens twice; the first, in BST, counts.
    $fall = $this->calculator()->forPurchasable($variation, $london, '1', $this->at('2026-10-24 12:00', 'Europe/London'));
    $this->assertSame('2026-10-25T00:30:00+00:00', $fall->getTimeline()?->current()->deadline->setTimezone($utc)->format('c'));
  }

  /**
   * Cutoffs at the very start and end of the day.
   */
  public function testMidnightCutoffs(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $policy = $this->loadPolicy();
    $policy->set('cutoff', '24:00')->set('clamp_to_closing', FALSE)->save();
    $this->assertSame('Tue 2026-12-01 00:00 > ship 2026-11-30, arrive 2026-12-02/2026-12-04', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 23:00')), 1)[0]);
    // A 00:00 cutoff means no order is handled on the day it is placed.
    $policy->set('cutoff', '00:00')->save();
    $this->assertSame('Tue 2026-12-01 00:00 > ship 2026-12-01, arrive 2026-12-03/2026-12-07', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00')), 1)[0]);
  }

  /**
   * A carrier calendar with Saturday deliveries shortens the window.
   */
  public function testTransitCalendar(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $this->createCalendar('carriers', 'America/Chicago', 'us_federal', [6 => '09:00-13:00']);
    $friday = $this->at('2026-12-04 10:00');
    $this->assertSame('Fri 2026-12-04 14:00 > ship 2026-12-04, arrive 2026-12-08/2026-12-10', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $friday), 1)[0]);
    $policy = $this->loadPolicy();
    $policy->set('transit', ['calendar' => 'carriers', 'min' => 2, 'max' => 4])->save();
    $this->assertSame('Fri 2026-12-04 14:00 > ship 2026-12-04, arrive 2026-12-07/2026-12-09', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $friday), 1)[0]);
    // No transit time: a ship date and no window.
    $policy->set('transit', ['calendar' => NULL, 'min' => NULL, 'max' => NULL])->save();
    $this->assertSame('Fri 2026-12-04 14:00 > ship 2026-12-04', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $friday), 1)[0]);
  }

  /**
   * A parcel promised no days in transit still arrives on a carrier's day.
   *
   * A warehouse that ships on Saturday mornings, with a courier that
   * delivers on weekdays: "0 to 1 days in transit" from a Saturday is
   * Monday, never the Saturday the courier does not deliver on.
   */
  public function testSameDayTransitOnCarrierDays(): void {
    $this->createCalendar('saturdays', 'America/Chicago', 'us_federal', [6 => '09:00-13:00']);
    $couriers = $this->createCalendar('couriers', 'America/Chicago');
    $this->addDay($couriers, '2026-12-09');
    $this->loadPolicy()
      ->set('calendar', 'saturdays')
      ->set('transit', ['calendar' => 'couriers', 'min' => 0, 'max' => 1])
      ->save();
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $this->assertSame('Fri 2026-12-04 14:00 > ship 2026-12-04, arrive 2026-12-04/2026-12-07', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-12-04 10:00')), 1)[0]);
    $this->assertSame('Sat 2026-12-05 13:00 > ship 2026-12-05, arrive 2026-12-07/2026-12-07', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-12-05 10:00')), 1)[0]);
    // A day the warehouse works and the courier does not.
    $this->assertSame('Wed 2026-12-09 14:00 > ship 2026-12-09, arrive 2026-12-10/2026-12-10', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-12-09 10:00')), 1)[0]);
  }

  /**
   * Settings out of range withhold the promise; they never break the page.
   *
   * Configuration from a deploy or a hand edit, and field values from an
   * import, are saved without validation. The status report lists an
   * invalid policy, and the product page is still served.
   */
  public function testInvalidSettings(): void {
    $logger = new CollectingLogger();
    \Drupal::service('logger.factory')->addLogger($logger);
    $this->installLeadTimeTrait();
    $monday = $this->at('2026-11-30 10:00');
    $tee = $this->createVariation('ACME-TEE', [$this->store]);

    // A lead time far past what the field allows, from an import.
    $saddle = $this->createVariation('ACME-SADDLE', [$this->store], [LeadTime::LEAD_FIELD => 5000]);
    $result = $this->calculator()->forPurchasable($saddle, $this->store, '1', $monday);
    $this->assertFalse($result->hasPromise());
    $this->assertSame(PromiseResult::REASON_SETTINGS, $result->getReason());
    $this->assertContains('commerce_product_variation:' . $saddle->id(), $result->getCacheTags(), 'Correcting the lead time refreshes the page.');
    $this->assertTrue($this->calculator()->forPurchasable($tee, $this->store, '1', $monday)->hasPromise());

    // Policy settings the form would not have saved, one at a time.
    $saved = \Drupal::service('config.storage')->read($this->policyConfigName('acme'));
    $this->assertIsArray($saved);
    $broken = [
      ['cutoff' => '2pm'],
      ['transit' => ['calendar' => NULL, 'min' => 5, 'max' => 2]],
      ['handling_days' => 9999],
    ];
    foreach ($broken as $values) {
      $this->writePolicyConfig($values + $saved);
      $result = $this->calculator()->forPurchasable($tee, $this->store, '1', $monday);
      $this->assertFalse($result->hasPromise());
      $this->assertSame(PromiseResult::REASON_SETTINGS, $result->getReason());
      $this->assertContains('config:commerce_delivery_promise.policy.acme', $result->getCacheTags(), 'Correcting the policy refreshes the page.');
    }

    $messages = $logger->messages['commerce_delivery_promise'] ?? [];
    $this->assertCount(4, $messages, 'Each problem is logged once.');
    $this->assertStringContainsString('The lead time must be between 0 and 2600 business days, not 5000.', $messages[0]);
    $this->assertStringContainsString('"2pm" is not a time between 00:00 and 24:00.', $messages[1]);

    // Corrected, the policy promises again.
    $this->writePolicyConfig($saved);
    $this->assertTrue($this->calculator()->forPurchasable($tee, $this->store, '1', $monday)->hasPromise());
  }

  /**
   * Writes a policy's configuration past validation, as a deploy can.
   *
   * @param array<string, mixed> $data
   *   The whole configuration.
   */
  private function writePolicyConfig(array $data): void {
    \Drupal::service('config.storage')->write($this->policyConfigName('acme'), $data);
    $this->loadPolicy();
    $calculator = $this->calculator();
    assert($calculator instanceof DeliveryPromiseCalculator);
    $calculator->resetPolicies();
  }

  /**
   * The horizon decides how many deadlines a timeline carries.
   */
  public function testHorizon(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $monday = $this->at('2026-11-30 10:00');
    // Fourteen days ahead: the eleven business days 30 Nov to 14 Dec.
    $this->assertCount(11, $this->segments($this->calculator()->forPurchasable($variation, $this->store, '1', $monday)));
    $policy = $this->loadPolicy();
    $display = $policy->get('display');
    $display['horizon_days'] = 1;
    $policy->set('display', $display)->save();
    $this->assertCount(2, $this->segments($this->calculator()->forPurchasable($variation, $this->store, '1', $monday)));
    // However long the calendar is closed, there is always a first deadline.
    $calendar = $this->loadCalendar();
    for ($day = 1; $day <= 20; $day++) {
      $this->addDay($calendar, sprintf('2026-12-%02d', $day));
    }
    $this->assertSame('Mon 2026-12-21 14:00 > ship 2026-12-21, arrive 2026-12-23/2026-12-28', $this->describe($this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 15:00')), 1)[0]);
  }

  /**
   * Returns a result's segments, failing when it has no promise.
   *
   * @return list<\Drupal\commerce_delivery_promise\Model\PromiseSegment>
   *   The segments.
   */
  private function segments(PromiseResult $result): array {
    $timeline = $result->getTimeline();
    $this->assertNotNull($timeline);
    return $timeline->getSegments();
  }

  /**
   * A calendar that cannot be used gives no promise and is logged once.
   */
  public function testCalendarErrors(): void {
    $logger = new CollectingLogger();
    \Drupal::service('logger.factory')->addLogger($logger);
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $other = $this->createVariation('ACME-CAP', [$this->store]);
    $calendar = $this->loadCalendar();
    for ($weekday = 1; $weekday <= 7; $weekday++) {
      $calendar->setHours($weekday, []);
    }
    $calendar->save();

    $result = $this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00'));
    $this->assertFalse($result->hasPromise());
    $this->assertSame(PromiseResult::REASON_CALENDAR, $result->getReason());
    $this->calculator()->forPurchasable($other, $this->store, '1', $this->at('2026-11-30 10:00'));
    $messages = $logger->messages['commerce_delivery_promise'] ?? [];
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('No delivery promise could be calculated with business calendar acme', $messages[0]);

    // A subscriber pointing a line at a calendar that does not exist.
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['warehouses' => ['NW-' => ['calendar' => 'missing']]]);
    $result = $this->calculator()->forPurchasable($this->createVariation('NW-TEE', [$this->store]), $this->store, '1', $this->at('2026-11-30 10:00'));
    $this->assertSame(PromiseResult::REASON_CALENDAR, $result->getReason());
    $this->assertContains('config:business_calendar_list', $result->getCacheTags());
  }

}
