<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Unit;

use Drupal\commerce_delivery_promise\Model\PromiseInputs;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the inputs of one line's promise.
 */
#[CoversClass(PromiseInputs::class)]
#[Group('commerce_delivery_promise')]
final class PromiseInputsTest extends UnitTestCase {

  /**
   * Cutoff times parse to minutes after midnight, 24:00 included.
   */
  #[DataProvider('providerTimes')]
  public function testParseTime(string $time, int $minutes): void {
    $this->assertSame($minutes, PromiseInputs::parseTime($time));
    $this->assertSame($time, PromiseInputs::formatTime($minutes));
  }

  /**
   * Valid times.
   *
   * @return array<string, array{string, int}>
   *   Times and their minutes.
   */
  public static function providerTimes(): array {
    return [
      'midnight' => ['00:00', 0],
      'one minute past' => ['00:01', 1],
      'two in the afternoon' => ['14:00', 840],
      'last minute' => ['23:59', 1439],
      'end of the day' => ['24:00', 1440],
    ];
  }

  /**
   * Anything but a 24-hour HH:MM time is refused.
   */
  #[DataProvider('providerBadTimes')]
  public function testParseTimeRejects(string $time): void {
    $this->expectException(\InvalidArgumentException::class);
    PromiseInputs::parseTime($time);
  }

  /**
   * Invalid times.
   *
   * @return array<string, array{string}>
   *   Times.
   */
  public static function providerBadTimes(): array {
    return [
      'empty' => [''],
      'no leading zero' => ['9:00'],
      'twelve-hour' => ['2:00 pm'],
      'past the end' => ['24:01'],
      'hour 25' => ['25:00'],
      'minute 60' => ['12:60'],
      'seconds' => ['12:00:00'],
      'trailing space' => ['12:00 '],
      'unicode digits' => ['١٢:٠٠'],
    ];
  }

  /**
   * Ship days add handling, lead time and backorder time only when backordered.
   */
  public function testDaysToShip(): void {
    $inputs = new PromiseInputs('acme', new \DateTimeZone('UTC'), 840, handlingDays: 1, leadDays: 2, backorderDays: 5);
    $this->assertSame(3, $inputs->getDaysToShip());
    $this->assertTrue($inputs->isPromisable());
    $inputs->setBackordered(TRUE);
    $this->assertSame(8, $inputs->getDaysToShip());
    $this->assertTrue($inputs->isPromisable());
  }

  /**
   * A backordered line without a backorder time has no promise.
   */
  public function testBackorderUnknown(): void {
    $inputs = new PromiseInputs('acme', new \DateTimeZone('UTC'), 840);
    $this->assertTrue($inputs->isPromisable());
    $inputs->setBackordered(TRUE);
    $this->assertFalse($inputs->isPromisable());
    $this->assertSame('backorder_unknown', $inputs->getUnpromisableReason());
    $inputs->setBackorderDays(0);
    $this->assertTrue($inputs->isPromisable());
    $inputs->withhold('erp_unavailable');
    $this->assertSame('erp_unavailable', $inputs->getUnpromisableReason());
    $inputs->withhold('');
    $this->assertSame('withheld', $inputs->getUnpromisableReason());
  }

  /**
   * Transit needs both ends, in order, or neither.
   */
  public function testTransit(): void {
    $inputs = new PromiseInputs('acme', new \DateTimeZone('UTC'), 840);
    $this->assertFalse($inputs->hasTransit());
    $this->assertSame('acme', $inputs->getEffectiveTransitCalendarId());
    $inputs->setTransitDays(2, 4)->setTransitCalendarId('northwind_carriers');
    $this->assertTrue($inputs->hasTransit());
    $this->assertSame('northwind_carriers', $inputs->getEffectiveTransitCalendarId());
    $inputs->setTransitCalendarId('');
    $this->assertSame('acme', $inputs->getEffectiveTransitCalendarId());
    $inputs->setTransitDays(NULL, NULL);
    $this->assertFalse($inputs->hasTransit());

    foreach ([[2, NULL], [NULL, 2], [3, 2], [-1, 2], [0, PromiseInputs::MAX_DAYS + 1]] as [$min, $max]) {
      try {
        $inputs->setTransitDays($min, $max);
        $this->fail(sprintf('Transit %s-%s was accepted.', var_export($min, TRUE), var_export($max, TRUE)));
      }
      catch (\InvalidArgumentException) {
        $this->assertFalse($inputs->hasTransit());
      }
    }
  }

  /**
   * Negative or absurd day counts and cutoffs are refused.
   */
  public function testRanges(): void {
    $inputs = new PromiseInputs('acme', new \DateTimeZone('UTC'), 840);
    $refused = 0;
    $calls = [
      fn () => $inputs->setHandlingDays(-1),
      fn () => $inputs->setLeadDays(PromiseInputs::MAX_DAYS + 1),
      fn () => $inputs->setBackorderDays(-3),
      fn () => $inputs->setCutoffMinutes(1441),
      fn () => $inputs->setCutoffMinutes(-1),
      fn () => $inputs->setCalendarId(''),
    ];
    foreach ($calls as $call) {
      try {
        $call();
      }
      catch (\InvalidArgumentException) {
        $refused++;
      }
    }
    $this->assertSame(count($calls), $refused);
    $this->assertSame(PromiseInputs::MAX_DAYS, $inputs->setLeadDays(PromiseInputs::MAX_DAYS)->getLeadDays());
  }

  /**
   * The array form names every input, for audits.
   */
  public function testToArray(): void {
    $inputs = new PromiseInputs('acme', new \DateTimeZone('Europe/London'), 1440, FALSE, 1, 2, 3, TRUE, 'northwind', 1, 3);
    $this->assertSame([
      'calendar' => 'acme',
      'timezone' => 'Europe/London',
      'cutoff' => '24:00',
      'clamp_to_closing' => FALSE,
      'handling_days' => 1,
      'lead_days' => 2,
      'backorder_days' => 3,
      'backordered' => TRUE,
      'transit_calendar' => 'northwind',
      'transit_min' => 1,
      'transit_max' => 3,
      'unpromisable' => NULL,
    ], $inputs->toArray());
  }

}
