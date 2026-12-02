<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Engine;

use Drupal\business_calendar\BusinessCalendarCalculatorInterface;
use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce_delivery_promise\Model\PromiseInputs;
use Drupal\commerce_delivery_promise\Model\PromiseSegment;
use Drupal\commerce_delivery_promise\Model\PromiseTimeline;

/**
 * Turns one line's inputs into its promise timeline.
 *
 * The rules, in the inputs' time zone:
 * - An order counts as received on the first business day, on or after the
 *   day it is placed, whose cutoff it beats. The cutoff is the configured
 *   wall-clock time, moved earlier to the calendar's closing time on a day
 *   it closes first (a short Christmas Eve) when clamping is on.
 * - It ships the given number of business days after it is received
 *   (handling, plus the item's lead time, plus its backorder time when
 *   backordered), counted the WORKDAY() way, so 0 ships that same day.
 * - It arrives the fewest to the most transit business days after it ships,
 *   counted on the transit calendar; no days in transit is the first day
 *   carriers deliver on or after the ship day.
 *
 * Each business day's cutoff is a deadline, so the timeline holds one
 * segment per business day from the start until the horizon, and always at
 * least one, however long the calendar is closed.
 *
 * @internal
 */
final class TimelineBuilder {

  /**
   * Business days tried before giving up on a cutoff that is always past.
   *
   * Only an inconsistent calendar could need this: cutoffs move forward with
   * the days, so at most one day's cutoff can be behind the start.
   */
  private const MAX_DAYS_TRIED = 4000;

  /**
   * Constructs the builder.
   *
   * @param \Drupal\business_calendar\BusinessCalendarCalculatorInterface $calculator
   *   Answers the business-day questions.
   */
  public function __construct(
    protected BusinessCalendarCalculatorInterface $calculator,
  ) {}

  /**
   * Builds a line's timeline.
   *
   * @param \Drupal\commerce_delivery_promise\Model\PromiseInputs $inputs
   *   The inputs; they must be promisable.
   * @param \DateTimeImmutable $from
   *   The instant the order would be placed.
   * @param int $horizonDays
   *   How many calendar days of deadlines to include after the first.
   * @param int $maxSegments
   *   The most segments to include; at least one.
   *
   * @throws \Drupal\business_calendar\Exception\BusinessCalendarException
   *   When a calendar is unknown, unusable or has no business days.
   * @throws \OutOfRangeException
   *   When the dates leave the years business calendars support.
   */
  public function build(PromiseInputs $inputs, \DateTimeImmutable $from, int $horizonDays, int $maxSegments): PromiseTimeline {
    if (!$inputs->isPromisable()) {
      throw new \LogicException('Inputs without a promise cannot be built into a timeline.');
    }
    $timezone = $inputs->getTimezone();
    $from = $from->setTimezone($timezone);
    $start = CalendarDate::fromDateTime($from, $timezone);
    $horizon = $start->addDays(max(0, $horizonDays));
    $maxSegments = max(1, $maxSegments);

    $segments = [];
    $day = $this->calculator->nextBusinessDay($inputs->getCalendarId(), $start, TRUE);
    for ($tried = 0; $tried < self::MAX_DAYS_TRIED; $tried++) {
      $deadline = $this->deadline($inputs, $day);
      // A cutoff at 24:00 followed by a day that closes at its first minute
      // could repeat an instant; a repeated deadline adds nothing.
      $after = $segments === [] ? $from : $segments[count($segments) - 1]->deadline;
      if ($deadline > $after) {
        $segments[] = $this->segment($inputs, $deadline, $day);
        if (count($segments) >= $maxSegments) {
          break;
        }
      }
      $day = $this->calculator->nextBusinessDay($inputs->getCalendarId(), $day);
      if ($segments !== [] && $day->isAfter($horizon)) {
        break;
      }
    }
    if ($segments === []) {
      throw new \RuntimeException(sprintf('No cutoff after %s was found on calendar "%s".', $from->format(\DateTimeInterface::ATOM), $inputs->getCalendarId()));
    }
    return new PromiseTimeline($from, $segments, $timezone);
  }

  /**
   * Returns the instant an order must beat to be received on a business day.
   *
   * The cutoff and the calendar's closing time are both wall-clock times, and
   * both are read on the store's clock: the store decides what time it is
   * when an order comes in, and a calendar's hours say what time of day the
   * warehouse closes. A calendar kept in another time zone than the store
   * (the US preset imports in New York) therefore never moves a cutoff
   * that the calendar's hours do not reach, and the status report says when
   * the two zones differ.
   */
  public function deadline(PromiseInputs $inputs, CalendarDate $day): \DateTimeImmutable {
    $timezone = $inputs->getTimezone();
    $minutes = $inputs->getCutoffMinutes();
    if ($inputs->isClampedToClosing()) {
      $ranges = $this->calculator->openingHours($inputs->getCalendarId(), $day);
      if ($ranges !== []) {
        $minutes = min($minutes, $ranges[count($ranges) - 1]->end);
      }
    }
    return $day->atMinutes($timezone, $minutes);
  }

  /**
   * Builds the segment for an order received on a business day.
   */
  protected function segment(PromiseInputs $inputs, \DateTimeImmutable $deadline, CalendarDate $received): PromiseSegment {
    $ship = $this->calculator->addBusinessDays($inputs->getCalendarId(), $received, $inputs->getDaysToShip());
    $earliest = NULL;
    $latest = NULL;
    $min = $inputs->getTransitMin();
    $max = $inputs->getTransitMax();
    if ($min !== NULL && $max !== NULL) {
      $transit = $inputs->getEffectiveTransitCalendarId();
      $earliest = $this->arrival($transit, $ship, $min);
      $latest = $this->arrival($transit, $ship, $max);
    }
    return new PromiseSegment($deadline, $received, $ship, $earliest, $latest, $inputs->isBackordered());
  }

  /**
   * Returns the day a parcel arrives after some business days in transit.
   *
   * Counted the WORKDAY() way, except that no days in transit means the
   * first day carriers deliver on or after the ship day: a warehouse that
   * ships on a Saturday, or on a day only the carriers have off, cannot
   * have the parcel delivered that day.
   */
  protected function arrival(string $calendar, CalendarDate $ship, int $days): CalendarDate {
    return $days === 0
      ? $this->calculator->nextBusinessDay($calendar, $ship, TRUE)
      : $this->calculator->addBusinessDays($calendar, $ship, $days);
  }

}
