<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Model;

/**
 * Everything that decides one line's promise, before it is calculated.
 *
 * The calculator fills this from the store's policy and the item's lead time
 * fields, then hands it to PromiseInputsEvent subscribers, which may change
 * any of it: a different calendar and cutoff for the warehouse an ERP says
 * the item ships from, a backorder flag from a stock system, or no promise at
 * all. It is mutable for exactly that reason; the calculator copies the
 * values it needs once the event has run.
 *
 * Day counts are business days of the relevant calendar. Times are minutes
 * after midnight on the wall clock of the time zone.
 */
final class PromiseInputs {

  /**
   * The most business days any single count may hold, about ten years.
   */
  public const MAX_DAYS = 2600;

  /**
   * Why there is no promise, or NULL while there is one.
   */
  private ?string $unpromisableReason = NULL;

  /**
   * Constructs the inputs.
   *
   * @param string $calendarId
   *   The business calendar that decides which days orders are processed and
   *   shipped.
   * @param \DateTimeZone $timezone
   *   The time zone of the cutoff and of "today".
   * @param int $cutoffMinutes
   *   The order cutoff, 0 to 1440 minutes after midnight.
   * @param bool $clampToClosing
   *   Whether the cutoff moves earlier on days the calendar closes before it.
   * @param int $handlingDays
   *   Business days between receiving and shipping an order.
   * @param int $leadDays
   *   Extra business days for this item, such as made-to-order time.
   * @param int|null $backorderDays
   *   Extra business days when the item is backordered; NULL when unknown,
   *   which means a backordered item gets no promise.
   * @param bool $backordered
   *   Whether the item is backordered.
   * @param string|null $transitCalendarId
   *   The calendar of the days carriers move parcels, or NULL to use
   *   $calendarId.
   * @param int|null $transitMin
   *   The fewest business days in transit, or NULL when unknown.
   * @param int|null $transitMax
   *   The most business days in transit, or NULL when unknown.
   */
  public function __construct(
    private string $calendarId,
    private \DateTimeZone $timezone,
    private int $cutoffMinutes,
    private bool $clampToClosing = TRUE,
    private int $handlingDays = 0,
    private int $leadDays = 0,
    private ?int $backorderDays = NULL,
    private bool $backordered = FALSE,
    private ?string $transitCalendarId = NULL,
    private ?int $transitMin = NULL,
    private ?int $transitMax = NULL,
  ) {
    $this->setCalendarId($calendarId);
    $this->setCutoffMinutes($cutoffMinutes);
    $this->setHandlingDays($handlingDays);
    $this->setLeadDays($leadDays);
    $this->setBackorderDays($backorderDays);
    $this->setTransitDays($transitMin, $transitMax);
  }

  /**
   * Parses a cutoff time such as "14:00" or "24:00" into minutes.
   *
   * @throws \InvalidArgumentException
   *   When the text is not a 24-hour time between 00:00 and 24:00.
   */
  public static function parseTime(string $time): int {
    if ($time === '24:00') {
      return 1440;
    }
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $matches)) {
      throw new \InvalidArgumentException(sprintf('"%s" is not a time between 00:00 and 24:00.', $time));
    }
    return ((int) $matches[1]) * 60 + (int) $matches[2];
  }

  /**
   * Formats minutes after midnight as "HH:MM".
   */
  public static function formatTime(int $minutes): string {
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
  }

  /**
   * Returns the business calendar's machine name.
   */
  public function getCalendarId(): string {
    return $this->calendarId;
  }

  /**
   * Sets the business calendar, for example a warehouse's own calendar.
   *
   * @return $this
   */
  public function setCalendarId(string $calendar_id): static {
    if ($calendar_id === '') {
      throw new \InvalidArgumentException('A promise needs a business calendar.');
    }
    $this->calendarId = $calendar_id;
    return $this;
  }

  /**
   * Returns the time zone of the cutoff and of "today".
   */
  public function getTimezone(): \DateTimeZone {
    return $this->timezone;
  }

  /**
   * Sets the time zone of the cutoff, for example a warehouse's own zone.
   *
   * @return $this
   */
  public function setTimezone(\DateTimeZone $timezone): static {
    $this->timezone = $timezone;
    return $this;
  }

  /**
   * Returns the cutoff in minutes after midnight, 0 to 1440.
   */
  public function getCutoffMinutes(): int {
    return $this->cutoffMinutes;
  }

  /**
   * Sets the cutoff in minutes after midnight.
   *
   * 1440 means the end of the day: every order placed on a business day is
   * received that day. 0 means no order is ever received on the day it is
   * placed.
   *
   * @return $this
   */
  public function setCutoffMinutes(int $minutes): static {
    if ($minutes < 0 || $minutes > 1440) {
      throw new \InvalidArgumentException('The cutoff must be between 00:00 and 24:00.');
    }
    $this->cutoffMinutes = $minutes;
    return $this;
  }

  /**
   * Returns whether the cutoff moves earlier when the calendar closes first.
   */
  public function isClampedToClosing(): bool {
    return $this->clampToClosing;
  }

  /**
   * Sets whether the cutoff moves earlier when the calendar closes first.
   *
   * @return $this
   */
  public function setClampToClosing(bool $clamp): static {
    $this->clampToClosing = $clamp;
    return $this;
  }

  /**
   * Returns the handling time in business days.
   */
  public function getHandlingDays(): int {
    return $this->handlingDays;
  }

  /**
   * Sets the handling time in business days.
   *
   * @return $this
   */
  public function setHandlingDays(int $days): static {
    $this->handlingDays = self::checkDays($days, 'handling');
    return $this;
  }

  /**
   * Returns the item's own lead time in business days.
   */
  public function getLeadDays(): int {
    return $this->leadDays;
  }

  /**
   * Sets the item's own lead time in business days.
   *
   * @return $this
   */
  public function setLeadDays(int $days): static {
    $this->leadDays = self::checkDays($days, 'lead');
    return $this;
  }

  /**
   * Returns the backorder lead time, or NULL when it is unknown.
   */
  public function getBackorderDays(): ?int {
    return $this->backorderDays;
  }

  /**
   * Sets the backorder lead time; NULL means a backorder cannot be promised.
   *
   * @return $this
   */
  public function setBackorderDays(?int $days): static {
    $this->backorderDays = $days === NULL ? NULL : self::checkDays($days, 'backorder');
    return $this;
  }

  /**
   * Returns whether the item is backordered.
   */
  public function isBackordered(): bool {
    return $this->backordered;
  }

  /**
   * Sets whether the item is backordered.
   *
   * @return $this
   */
  public function setBackordered(bool $backordered): static {
    $this->backordered = $backordered;
    return $this;
  }

  /**
   * Returns the transit calendar's machine name, or NULL for the main one.
   */
  public function getTransitCalendarId(): ?string {
    return $this->transitCalendarId;
  }

  /**
   * Returns the calendar that transit days are counted on.
   */
  public function getEffectiveTransitCalendarId(): string {
    return $this->transitCalendarId ?? $this->calendarId;
  }

  /**
   * Sets the transit calendar; NULL counts transit on the main calendar.
   *
   * @return $this
   */
  public function setTransitCalendarId(?string $calendar_id): static {
    $this->transitCalendarId = $calendar_id === '' ? NULL : $calendar_id;
    return $this;
  }

  /**
   * Returns the fewest business days in transit, or NULL when unknown.
   */
  public function getTransitMin(): ?int {
    return $this->transitMin;
  }

  /**
   * Returns the most business days in transit, or NULL when unknown.
   */
  public function getTransitMax(): ?int {
    return $this->transitMax;
  }

  /**
   * Returns whether a delivery window can be calculated.
   */
  public function hasTransit(): bool {
    return $this->transitMin !== NULL && $this->transitMax !== NULL;
  }

  /**
   * Sets the transit time; both NULL means no delivery window is promised.
   *
   * @return $this
   *
   * @throws \InvalidArgumentException
   *   When only one is given, either is negative, or the minimum is larger.
   */
  public function setTransitDays(?int $min, ?int $max): static {
    if (($min === NULL) !== ($max === NULL)) {
      throw new \InvalidArgumentException('Give both the fewest and the most transit days, or neither.');
    }
    if ($min !== NULL && $max !== NULL) {
      self::checkDays($min, 'transit');
      self::checkDays($max, 'transit');
      if ($min > $max) {
        throw new \InvalidArgumentException(sprintf('The fewest transit days (%d) cannot be more than the most (%d).', $min, $max));
      }
    }
    $this->transitMin = $min;
    $this->transitMax = $max;
    return $this;
  }

  /**
   * Returns why there is no promise, or NULL when there can be one.
   *
   * A backordered item without a backorder lead time has no promise even if
   * nothing marked it so.
   */
  public function getUnpromisableReason(): ?string {
    if ($this->unpromisableReason !== NULL) {
      return $this->unpromisableReason;
    }
    if ($this->backordered && $this->backorderDays === NULL) {
      return 'backorder_unknown';
    }
    return NULL;
  }

  /**
   * Returns whether a promise can be made.
   */
  public function isPromisable(): bool {
    return $this->getUnpromisableReason() === NULL;
  }

  /**
   * Withholds the promise for this line, for a reason a site can log.
   *
   * @param string $reason
   *   A short machine-readable reason, such as "erp_unavailable".
   *
   * @return $this
   */
  public function withhold(string $reason): static {
    $this->unpromisableReason = $reason === '' ? 'withheld' : $reason;
    return $this;
  }

  /**
   * Returns the business days between receiving and shipping the order.
   */
  public function getDaysToShip(): int {
    return $this->handlingDays + $this->leadDays + ($this->backordered ? (int) $this->backorderDays : 0);
  }

  /**
   * Returns the inputs as a plain array, for audits and Drush output.
   *
   * @return array<string, mixed>
   *   The inputs.
   */
  public function toArray(): array {
    return [
      'calendar' => $this->calendarId,
      'timezone' => $this->timezone->getName(),
      'cutoff' => self::formatTime($this->cutoffMinutes),
      'clamp_to_closing' => $this->clampToClosing,
      'handling_days' => $this->handlingDays,
      'lead_days' => $this->leadDays,
      'backorder_days' => $this->backorderDays,
      'backordered' => $this->backordered,
      'transit_calendar' => $this->getEffectiveTransitCalendarId(),
      'transit_min' => $this->transitMin,
      'transit_max' => $this->transitMax,
      'unpromisable' => $this->getUnpromisableReason(),
    ];
  }

  /**
   * Checks a count of days.
   */
  private static function checkDays(int $days, string $what): int {
    if ($days < 0 || $days > self::MAX_DAYS) {
      throw new \InvalidArgumentException(sprintf('The %s time must be between 0 and %d business days, not %d.', $what, self::MAX_DAYS, $days));
    }
    return $days;
  }

}
