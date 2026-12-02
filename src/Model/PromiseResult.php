<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Model;

use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyTrait;

/**
 * The promise for a line, a shipment, an order or a purchasable entity.
 *
 * A result always exists; its timeline is NULL when no promise can be made,
 * and the reason says why. It carries the cacheability of everything that
 * went into it (the policy, calendars, products, stock), to which the
 * caller adds a max-age from the timeline. Results for a whole hold the
 * results of their parts as children, keyed "order_item:ID" or
 * "shipment:ID".
 */
final class PromiseResult implements RefinableCacheableDependencyInterface {

  use RefinableCacheableDependencyTrait;

  /**
   * No policy applies to the store or the item.
   */
  public const REASON_NO_POLICY = 'no_policy';

  /**
   * The policy leaves this product variation type out; wholes skip it.
   */
  public const REASON_EXCLUDED = 'excluded';

  /**
   * A calendar could not be used; the error is logged.
   */
  public const REASON_CALENDAR = 'calendar_error';

  /**
   * The policy's settings or the item's lead time are out of range.
   *
   * Only values saved without validation can be: configuration from a
   * deploy or a hand edit, or a field value from an import. It is logged,
   * and the status report lists an invalid policy.
   */
  public const REASON_SETTINGS = 'invalid_settings';

  /**
   * An event subscriber threw while the promise was shown; it is logged.
   */
  public const REASON_SUBSCRIBER = 'subscriber_error';

  /**
   * A line of the whole has no promise, so the whole has none either.
   */
  public const REASON_INCOMPLETE = 'incomplete';

  /**
   * There is nothing to promise, such as an empty cart.
   */
  public const REASON_EMPTY = 'empty';

  /**
   * Constructs a result.
   *
   * @param string $subject
   *   What the result is for: "purchasable", "order_item", "shipment" or
   *   "order".
   * @param \Drupal\commerce_delivery_promise\Model\PromiseTimeline|null $timeline
   *   The timeline, or NULL when there is no promise.
   * @param string|null $reason
   *   Why there is no promise; NULL when there is one.
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface|null $policy
   *   The policy that decided it, if any.
   * @param \Drupal\commerce_delivery_promise\Model\PromiseInputs|null $inputs
   *   The inputs after subscribers changed them, for a single line.
   * @param array<string, \Drupal\commerce_delivery_promise\Model\PromiseResult> $children
   *   Results of the parts, keyed "order_item:ID" or "shipment:ID".
   * @param string $label
   *   A label for the part, such as an order item's title, for listings.
   */
  public function __construct(
    public readonly string $subject,
    private ?PromiseTimeline $timeline,
    private ?string $reason = NULL,
    public readonly ?PromisePolicyInterface $policy = NULL,
    public readonly ?PromiseInputs $inputs = NULL,
    private array $children = [],
    public readonly string $label = '',
  ) {
    if ($timeline === NULL && $reason === NULL) {
      $this->reason = 'withheld';
    }
    if ($timeline !== NULL) {
      $this->reason = NULL;
    }
  }

  /**
   * Returns whether there is a promise.
   */
  public function hasPromise(): bool {
    return $this->timeline !== NULL;
  }

  /**
   * Returns the timeline, or NULL when there is no promise.
   */
  public function getTimeline(): ?PromiseTimeline {
    return $this->timeline;
  }

  /**
   * Replaces the timeline; NULL withholds the promise for a reason.
   *
   * @return $this
   */
  public function setTimeline(?PromiseTimeline $timeline, ?string $reason = NULL): static {
    $this->timeline = $timeline;
    $this->reason = $timeline === NULL ? ($reason ?? 'withheld') : NULL;
    return $this;
  }

  /**
   * Returns why there is no promise, or NULL when there is one.
   */
  public function getReason(): ?string {
    return $this->reason;
  }

  /**
   * Returns the results of the parts.
   *
   * @return array<string, \Drupal\commerce_delivery_promise\Model\PromiseResult>
   *   Keyed "order_item:ID" or "shipment:ID".
   */
  public function getChildren(): array {
    return $this->children;
  }

  /**
   * Returns the result of one part, or NULL.
   */
  public function getChild(string $key): ?PromiseResult {
    return $this->children[$key] ?? NULL;
  }

  /**
   * Returns whether the parts' current promises differ from one another.
   *
   * Parts the policy leaves out, such as a gift card, are not compared: the
   * whole is promised without them.
   */
  public function partsDiffer(): bool {
    $first = NULL;
    foreach ($this->children as $child) {
      if ($child->getReason() === self::REASON_EXCLUDED) {
        continue;
      }
      $segment = $child->getTimeline()?->current();
      if ($segment === NULL) {
        return TRUE;
      }
      if ($first === NULL) {
        $first = $segment;
      }
      elseif (!$first->promisesSameAs($segment) || $first->deadline != $segment->deadline) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
