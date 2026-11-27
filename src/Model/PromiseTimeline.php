<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Model;

/**
 * The promises a line or an order gets, depending on when it is placed.
 *
 * A promise is a step function of the order time: it holds until a cutoff
 * passes, then becomes the next business day's promise. A timeline lists the
 * steps from an instant onwards, as segments with increasing deadlines, so a
 * page can carry the next several of them and a browser can move on when a
 * cutoff passes without asking the server.
 */
final class PromiseTimeline implements \JsonSerializable {

  /**
   * The segments, in order of deadline.
   *
   * @var non-empty-list<\Drupal\commerce_delivery_promise\Model\PromiseSegment>
   */
  private array $segments;

  /**
   * Constructs a timeline.
   *
   * @param \DateTimeImmutable $from
   *   The instant the timeline starts at; the first segment applies to an
   *   order placed then.
   * @param list<\Drupal\commerce_delivery_promise\Model\PromiseSegment> $segments
   *   The segments, with strictly increasing deadlines after $from.
   * @param \DateTimeZone $timezone
   *   The time zone that "today" and cutoff times are shown in.
   *
   * @throws \InvalidArgumentException
   *   When there are no segments or their deadlines are out of order.
   */
  public function __construct(
    public readonly \DateTimeImmutable $from,
    array $segments,
    public readonly \DateTimeZone $timezone,
  ) {
    if ($segments === []) {
      throw new \InvalidArgumentException('A promise timeline needs at least one segment.');
    }
    $previous = $from;
    foreach ($segments as $segment) {
      if (!$segment instanceof PromiseSegment) {
        throw new \InvalidArgumentException('A promise timeline holds only segments.');
      }
      if ($segment->deadline <= $previous) {
        throw new \InvalidArgumentException('Segment deadlines must increase and follow the start of the timeline.');
      }
      $previous = $segment->deadline;
    }
    $this->segments = array_values($segments);
  }

  /**
   * Returns the segments, in order of deadline.
   *
   * @return non-empty-list<\Drupal\commerce_delivery_promise\Model\PromiseSegment>
   *   The segments.
   */
  public function getSegments(): array {
    return $this->segments;
  }

  /**
   * Returns the promise for an order placed at the start of the timeline.
   */
  public function current(): PromiseSegment {
    return $this->segments[0];
  }

  /**
   * Returns the promise for an order placed at an instant.
   *
   * @return \Drupal\commerce_delivery_promise\Model\PromiseSegment|null
   *   The segment, or NULL when the instant is before the timeline starts or
   *   after its last deadline.
   */
  public function at(\DateTimeInterface $instant): ?PromiseSegment {
    if ($instant < $this->from) {
      return NULL;
    }
    foreach ($this->segments as $segment) {
      if ($instant < $segment->deadline) {
        return $segment;
      }
    }
    return NULL;
  }

  /**
   * Returns the last instant the timeline knows the promise for.
   */
  public function getExpiry(): \DateTimeImmutable {
    return $this->segments[count($this->segments) - 1]->deadline;
  }

  /**
   * Returns the seconds from an instant until the current promise changes.
   *
   * This is the max-age of anything rendered from the current segment.
   *
   * @param int $now
   *   A Unix timestamp.
   */
  public function secondsUntilChange(int $now): int {
    foreach ($this->segments as $segment) {
      if ($segment->deadline->getTimestamp() > $now) {
        return $segment->deadline->getTimestamp() - $now;
      }
    }
    return 0;
  }

  /**
   * Returns a copy without the segments whose deadline has passed.
   *
   * @return self|null
   *   The remaining timeline, or NULL when every deadline has passed.
   */
  public function since(\DateTimeImmutable $instant): ?self {
    $remaining = array_values(array_filter($this->segments, static fn (PromiseSegment $segment): bool => $segment->deadline > $instant));
    if ($remaining === []) {
      return NULL;
    }
    return new self($instant > $this->from ? $instant : $this->from, $remaining, $this->timezone);
  }

  /**
   * Returns a copy with other segments.
   *
   * @param list<\Drupal\commerce_delivery_promise\Model\PromiseSegment> $segments
   *   The segments.
   */
  public function withSegments(array $segments): self {
    return new self($this->from, $segments, $this->timezone);
  }

  /**
   * {@inheritdoc}
   *
   * @return array{from: string, timezone: string, segments: non-empty-list<\Drupal\commerce_delivery_promise\Model\PromiseSegment>}
   *   The timeline.
   */
  public function jsonSerialize(): array {
    return [
      'from' => $this->from->format(\DateTimeInterface::ATOM),
      'timezone' => $this->timezone->getName(),
      'segments' => $this->segments,
    ];
  }

}
