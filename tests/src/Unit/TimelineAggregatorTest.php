<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Unit;

use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce_delivery_promise\Engine\TimelineAggregator;
use Drupal\commerce_delivery_promise\Model\PromiseSegment;
use Drupal\commerce_delivery_promise\Model\PromiseTimeline;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests combining lines' timelines into the timeline of the whole.
 */
#[CoversClass(TimelineAggregator::class)]
#[CoversClass(PromiseTimeline::class)]
#[CoversClass(PromiseSegment::class)]
#[Group('commerce_delivery_promise')]
final class TimelineAggregatorTest extends UnitTestCase {

  /**
   * The time zone of the fixtures.
   */
  private \DateTimeZone $zone;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->zone = new \DateTimeZone('America/Chicago');
  }

  /**
   * Builds an instant in Chicago.
   */
  private function at(string $time): \DateTimeImmutable {
    return new \DateTimeImmutable($time, $this->zone);
  }

  /**
   * Builds a segment: deadline, ship date and optional window.
   */
  private function segment(string $deadline, string $ship, ?string $earliest = NULL, ?string $latest = NULL, bool $backordered = FALSE): PromiseSegment {
    return new PromiseSegment(
      $this->at($deadline),
      CalendarDate::fromString(substr($deadline, 0, 10)),
      CalendarDate::fromString($ship),
      $earliest === NULL ? NULL : CalendarDate::fromString($earliest),
      $latest === NULL ? NULL : CalendarDate::fromString($latest),
      $backordered,
    );
  }

  /**
   * One timeline comes back as it was.
   */
  public function testSingle(): void {
    $timeline = new PromiseTimeline($this->at('2026-11-30 09:00'), [
      $this->segment('2026-11-30 14:00', '2026-11-30', '2026-12-02', '2026-12-04'),
      $this->segment('2026-12-01 14:00', '2026-12-01', '2026-12-03', '2026-12-07'),
    ], $this->zone);
    $this->assertEquals($timeline, TimelineAggregator::combine([$timeline]));
  }

  /**
   * Two warehouses: the whole ships with the later line, at all their cutoffs.
   */
  public function testTwoWarehouses(): void {
    $from = $this->at('2026-11-30 09:00');
    // Acme's warehouse ships the same day before 14:00.
    $acme = new PromiseTimeline($from, [
      $this->segment('2026-11-30 14:00', '2026-11-30', '2026-12-02', '2026-12-03'),
      $this->segment('2026-12-01 14:00', '2026-12-01', '2026-12-03', '2026-12-04'),
      $this->segment('2026-12-02 14:00', '2026-12-02', '2026-12-04', '2026-12-07'),
    ], $this->zone);
    // Northwind's ships the same day before 12:00 and takes longer.
    $northwind = new PromiseTimeline($from, [
      $this->segment('2026-11-30 12:00', '2026-11-30', '2026-12-03', '2026-12-04'),
      $this->segment('2026-12-01 12:00', '2026-12-01', '2026-12-04', '2026-12-07'),
      $this->segment('2026-12-02 12:00', '2026-12-02', '2026-12-07', '2026-12-08'),
    ], $this->zone);
    $whole = TimelineAggregator::combine([$acme, $northwind]);

    $rows = array_map(static fn (PromiseSegment $s): string => $s->deadline->format('m-d H:i') . ' ' . $s->shipDate . ' ' . $s->deliveryEarliest . '/' . $s->deliveryLatest, $whole->getSegments());
    $this->assertSame([
      // Before noon both ship today; the cart arrives with Northwind's line.
      '11-30 12:00 2026-11-30 2026-12-03/2026-12-04',
      // From noon Northwind's line ships tomorrow, so the cart does too.
      // Acme's 14:00 cutoff changes nothing the customer is told (Northwind
      // decides), so the segments up to tomorrow noon are one.
      '12-01 12:00 2026-12-01 2026-12-04/2026-12-07',
      // The same pattern a day later, ending where Northwind's data ends.
      '12-02 12:00 2026-12-02 2026-12-07/2026-12-08',
    ], $rows);
  }

  /**
   * Neighbors that promise the same merge, keeping the later deadline.
   */
  public function testMerge(): void {
    $from = $this->at('2026-11-30 09:00');
    $a = new PromiseTimeline($from, [
      $this->segment('2026-11-30 12:00', '2026-12-02'),
      $this->segment('2026-11-30 14:00', '2026-12-02'),
      $this->segment('2026-12-01 14:00', '2026-12-03'),
    ], $this->zone);
    $merged = TimelineAggregator::merge($a);
    $this->assertCount(2, $merged->getSegments());
    $this->assertEquals($this->at('2026-11-30 14:00'), $merged->current()->deadline);
    $this->assertSame('2026-12-02', (string) $merged->current()->shipDate);
  }

  /**
   * The whole knows nothing beyond its shortest line's last deadline.
   */
  public function testTruncatesAtShortestLine(): void {
    $from = $this->at('2026-11-30 09:00');
    $long = new PromiseTimeline($from, [
      $this->segment('2026-11-30 14:00', '2026-11-30'),
      $this->segment('2026-12-01 14:00', '2026-12-01'),
      $this->segment('2026-12-02 14:00', '2026-12-02'),
    ], $this->zone);
    $short = new PromiseTimeline($from, [
      $this->segment('2026-11-30 14:00', '2026-12-01'),
    ], $this->zone);
    $whole = TimelineAggregator::combine([$long, $short]);
    $this->assertEquals($this->at('2026-11-30 14:00'), $whole->getExpiry());
  }

  /**
   * One line without a window leaves the whole without one; backorder spreads.
   */
  public function testWindowAndBackorder(): void {
    $from = $this->at('2026-11-30 09:00');
    $windowed = new PromiseTimeline($from, [$this->segment('2026-11-30 14:00', '2026-11-30', '2026-12-02', '2026-12-03')], $this->zone);
    $bare = new PromiseTimeline($from, [$this->segment('2026-11-30 14:00', '2026-12-07', backordered: TRUE)], $this->zone);
    $whole = TimelineAggregator::combine([$windowed, $bare]);
    $segment = $whole->current();
    $this->assertFalse($segment->hasDeliveryWindow());
    $this->assertTrue($segment->backordered);
    $this->assertSame('2026-12-07', (string) $segment->shipDate);
  }

  /**
   * Deadlines from other time zones are compared as instants.
   */
  public function testTimeZones(): void {
    $from = new \DateTimeImmutable('2026-11-30 15:00', new \DateTimeZone('UTC'));
    $london = new PromiseTimeline($from, [
      new PromiseSegment(new \DateTimeImmutable('2026-11-30 16:00', new \DateTimeZone('Europe/London')), CalendarDate::fromString('2026-11-30'), CalendarDate::fromString('2026-11-30')),
    ], new \DateTimeZone('Europe/London'));
    $chicago = new PromiseTimeline($from, [
      // 14:00 in Chicago is 20:00 in London, after London's cutoff.
      new PromiseSegment(new \DateTimeImmutable('2026-11-30 14:00', $this->zone), CalendarDate::fromString('2026-11-30'), CalendarDate::fromString('2026-11-30')),
    ], $this->zone);
    $whole = TimelineAggregator::combine([$chicago, $london], $this->zone);
    $this->assertSame('America/Chicago', $whole->timezone->getName());
    $this->assertSame(['2026-11-30T16:00:00+00:00'], array_map(static fn (PromiseSegment $s): string => $s->deadline->setTimezone(new \DateTimeZone('UTC'))->format('c'), $whole->getSegments()));
  }

  /**
   * Nothing to combine is a programming error.
   */
  public function testEmpty(): void {
    $this->expectException(\InvalidArgumentException::class);
    TimelineAggregator::combine([]);
  }

  /**
   * Timelines and segments refuse inconsistent data.
   */
  public function testInvariants(): void {
    $from = $this->at('2026-11-30 09:00');
    $cases = [
      'no segments' => fn () => new PromiseTimeline($from, [], $this->zone),
      'deadline before start' => fn () => new PromiseTimeline($from, [$this->segment('2026-11-30 08:00', '2026-11-30')], $this->zone),
      'deadlines out of order' => fn () => new PromiseTimeline($from, [
        $this->segment('2026-12-01 14:00', '2026-12-01'),
        $this->segment('2026-11-30 14:00', '2026-11-30'),
      ], $this->zone),
      'half a window' => fn () => new PromiseSegment($this->at('2026-11-30 14:00'), CalendarDate::fromString('2026-11-30'), CalendarDate::fromString('2026-11-30'), CalendarDate::fromString('2026-12-01')),
      'window reversed' => fn () => $this->segment('2026-11-30 14:00', '2026-11-30', '2026-12-04', '2026-12-02'),
      'ships before received' => fn () => $this->segment('2026-11-30 14:00', '2026-11-29'),
    ];
    foreach ($cases as $label => $case) {
      try {
        $case();
        $this->fail("$label was accepted.");
      }
      catch (\InvalidArgumentException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  /**
   * Looking up a promise by instant, and the seconds until it changes.
   */
  public function testLookup(): void {
    $timeline = new PromiseTimeline($this->at('2026-11-30 09:00'), [
      $this->segment('2026-11-30 14:00', '2026-11-30'),
      $this->segment('2026-12-01 14:00', '2026-12-01'),
    ], $this->zone);
    $this->assertNull($timeline->at($this->at('2026-11-30 08:59')));
    $this->assertSame('2026-11-30', (string) $timeline->at($this->at('2026-11-30 13:59:59'))?->shipDate);
    // The cutoff itself is too late.
    $this->assertSame('2026-12-01', (string) $timeline->at($this->at('2026-11-30 14:00'))?->shipDate);
    $this->assertNull($timeline->at($this->at('2026-12-01 14:00')));
    $this->assertSame(5 * 3600, $timeline->secondsUntilChange($this->at('2026-11-30 09:00')->getTimestamp()));
    $this->assertSame(0, $timeline->secondsUntilChange($this->at('2026-12-02 00:00')->getTimestamp()));
    $since = $timeline->since($this->at('2026-11-30 15:00'));
    $this->assertNotNull($since);
    $this->assertCount(1, $since->getSegments());
    $this->assertNull($timeline->since($this->at('2026-12-01 14:00')));
  }

}
