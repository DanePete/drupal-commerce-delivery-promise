<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Engine;

use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce_delivery_promise\Model\PromiseSegment;
use Drupal\commerce_delivery_promise\Model\PromiseTimeline;

/**
 * Combines the timelines of several lines into the timeline of the whole.
 *
 * A cart or a shipment is complete when its last line ships and arrives, so
 * at any order time the whole ships on the latest of the lines' ship dates
 * and its window is the latest of their earliest and latest delivery days.
 * Each line's promise only changes at its own deadlines, so the whole can
 * only change at the union of them: one segment per distinct deadline, with
 * neighbors that promise the same thing merged. A cart holding items from
 * two warehouses with different cutoffs therefore counts down to whichever
 * cutoff actually changes what the customer is told.
 *
 * @internal
 */
final class TimelineAggregator {

  /**
   * Combines timelines.
   *
   * @param list<\Drupal\commerce_delivery_promise\Model\PromiseTimeline> $timelines
   *   The timelines of the lines; at least one.
   * @param \DateTimeZone|null $timezone
   *   The time zone of the result; NULL keeps the first timeline's.
   *
   * @throws \InvalidArgumentException
   *   When no timeline is given.
   */
  public static function combine(array $timelines, ?\DateTimeZone $timezone = NULL): PromiseTimeline {
    if ($timelines === []) {
      throw new \InvalidArgumentException('There is nothing to combine.');
    }
    $timelines = array_values($timelines);
    $timezone ??= $timelines[0]->timezone;
    if (count($timelines) === 1) {
      return self::merge(new PromiseTimeline($timelines[0]->from, $timelines[0]->getSegments(), $timezone));
    }

    // Beyond the shortest timeline nothing is known about that line.
    $from = $timelines[0]->from;
    $limit = $timelines[0]->getExpiry()->getTimestamp();
    foreach ($timelines as $timeline) {
      $from = max($from, $timeline->from);
      $limit = min($limit, $timeline->getExpiry()->getTimestamp());
    }

    $deadlines = [];
    foreach ($timelines as $timeline) {
      foreach ($timeline->getSegments() as $segment) {
        $timestamp = $segment->deadline->getTimestamp();
        if ($timestamp <= $limit && $timestamp > $from->getTimestamp() && !isset($deadlines[$timestamp])) {
          $deadlines[$timestamp] = $segment->deadline;
        }
      }
    }
    ksort($deadlines);

    $segments = [];
    $positions = array_fill(0, count($timelines), 0);
    foreach ($deadlines as $timestamp => $deadline) {
      $parts = [];
      foreach ($timelines as $index => $timeline) {
        $line_segments = $timeline->getSegments();
        // Each line's segment for orders just before this deadline is its
        // first segment ending at or after it; deadlines only increase, so
        // the search resumes where it stopped.
        while ($line_segments[$positions[$index]]->deadline->getTimestamp() < $timestamp) {
          $positions[$index]++;
        }
        $parts[] = $line_segments[$positions[$index]];
      }
      $segments[] = self::combineSegments($deadline->setTimezone($timezone), $parts);
    }

    return self::merge(new PromiseTimeline($from, $segments, $timezone));
  }

  /**
   * Combines the segments that apply to the lines at one deadline.
   *
   * @param \DateTimeImmutable $deadline
   *   The deadline of the combined segment.
   * @param non-empty-list<\Drupal\commerce_delivery_promise\Model\PromiseSegment> $parts
   *   One segment per line.
   */
  private static function combineSegments(\DateTimeImmutable $deadline, array $parts): PromiseSegment {
    $received = $parts[0]->receivedDate;
    $ship = $parts[0]->shipDate;
    $earliest = $parts[0]->deliveryEarliest;
    $latest = $parts[0]->deliveryLatest;
    $windowKnown = $parts[0]->hasDeliveryWindow();
    $backordered = FALSE;
    foreach ($parts as $part) {
      $received = self::later($received, $part->receivedDate);
      $ship = self::later($ship, $part->shipDate);
      $backordered = $backordered || $part->backordered;
      if (!$part->hasDeliveryWindow()) {
        // One line without a window leaves the whole without one: a window
        // that ignores a line would be a promise nobody can keep.
        $windowKnown = FALSE;
        continue;
      }
      $earliest = $earliest === NULL ? $part->deliveryEarliest : self::later($earliest, $part->deliveryEarliest);
      $latest = $latest === NULL ? $part->deliveryLatest : self::later($latest, $part->deliveryLatest);
    }
    return new PromiseSegment(
      $deadline,
      $received,
      $ship,
      $windowKnown ? $earliest : NULL,
      $windowKnown ? $latest : NULL,
      $backordered,
    );
  }

  /**
   * Merges neighboring segments that promise the same thing.
   *
   * The later deadline is kept: an order placed before it gets the same
   * promise as one placed before the earlier deadline.
   */
  public static function merge(PromiseTimeline $timeline): PromiseTimeline {
    $merged = [];
    foreach ($timeline->getSegments() as $segment) {
      $last = count($merged) - 1;
      if ($last >= 0 && $merged[$last]->promisesSameAs($segment)) {
        $merged[$last] = $segment;
        continue;
      }
      $merged[] = $segment;
    }
    return $timeline->withSegments(array_values($merged));
  }

  /**
   * Returns the later of two dates.
   */
  private static function later(CalendarDate $a, ?CalendarDate $b): CalendarDate {
    return $b !== NULL && $b->isAfter($a) ? $b : $a;
  }

}
