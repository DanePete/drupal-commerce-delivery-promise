<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Model;

use Drupal\business_calendar\Model\CalendarDate;

/**
 * One step of a promise timeline: what an order placed before a deadline gets.
 *
 * An order placed before $deadline (and at or after the previous segment's
 * deadline) is received on $receivedDate, ships on $shipDate and arrives
 * between $deliveryEarliest and $deliveryLatest. Dates are calendar dates,
 * free of time zones; the deadline is an instant.
 */
final class PromiseSegment implements \JsonSerializable {

  /**
   * Constructs a segment.
   *
   * @param \DateTimeImmutable $deadline
   *   The first instant at which an order no longer gets this promise.
   * @param \Drupal\business_calendar\Model\CalendarDate $receivedDate
   *   The business day the order counts as received.
   * @param \Drupal\business_calendar\Model\CalendarDate $shipDate
   *   The day the order ships.
   * @param \Drupal\business_calendar\Model\CalendarDate|null $deliveryEarliest
   *   The earliest delivery day, or NULL when no window is known.
   * @param \Drupal\business_calendar\Model\CalendarDate|null $deliveryLatest
   *   The latest delivery day, or NULL when no window is known.
   * @param bool $backordered
   *   Whether a backordered item decides this promise.
   */
  public function __construct(
    public readonly \DateTimeImmutable $deadline,
    public readonly CalendarDate $receivedDate,
    public readonly CalendarDate $shipDate,
    public readonly ?CalendarDate $deliveryEarliest = NULL,
    public readonly ?CalendarDate $deliveryLatest = NULL,
    public readonly bool $backordered = FALSE,
  ) {
    if (($deliveryEarliest === NULL) !== ($deliveryLatest === NULL)) {
      throw new \InvalidArgumentException('A delivery window needs both an earliest and a latest day.');
    }
    if ($deliveryEarliest !== NULL && $deliveryLatest !== NULL && $deliveryLatest->isBefore($deliveryEarliest)) {
      throw new \InvalidArgumentException('A delivery window cannot end before it starts.');
    }
    if ($shipDate->isBefore($receivedDate)) {
      throw new \InvalidArgumentException('An order cannot ship before it is received.');
    }
  }

  /**
   * Returns whether a delivery window is known.
   */
  public function hasDeliveryWindow(): bool {
    return $this->deliveryEarliest !== NULL;
  }

  /**
   * Returns whether two segments promise the same thing to the customer.
   *
   * The received date is left out: the customer is told when the order
   * ships and arrives, so two segments that differ only there read the same.
   */
  public function promisesSameAs(PromiseSegment $other): bool {
    return $this->shipDate->equals($other->shipDate)
      && self::sameDate($this->deliveryEarliest, $other->deliveryEarliest)
      && self::sameDate($this->deliveryLatest, $other->deliveryLatest)
      && $this->backordered === $other->backordered;
  }

  /**
   * Returns a copy with another deadline.
   */
  public function withDeadline(\DateTimeImmutable $deadline): self {
    return new self($deadline, $this->receivedDate, $this->shipDate, $this->deliveryEarliest, $this->deliveryLatest, $this->backordered);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, string|bool|null>
   *   The segment with ISO 8601 dates and an ATOM deadline.
   */
  public function jsonSerialize(): array {
    return [
      'deadline' => $this->deadline->format(\DateTimeInterface::ATOM),
      'received' => $this->receivedDate->toString(),
      'ship' => $this->shipDate->toString(),
      'delivery_earliest' => $this->deliveryEarliest?->toString(),
      'delivery_latest' => $this->deliveryLatest?->toString(),
      'backordered' => $this->backordered,
    ];
  }

  /**
   * Compares two optional dates.
   */
  private static function sameDate(?CalendarDate $a, ?CalendarDate $b): bool {
    return $a === NULL ? $b === NULL : ($b !== NULL && $a->equals($b));
  }

}
