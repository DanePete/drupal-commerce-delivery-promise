<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Event;

use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\commerce_delivery_promise\Model\PromiseContext;
use Drupal\commerce_delivery_promise\Model\PromiseInputs;
use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyTrait;

/**
 * Lets modules change one line's inputs before its promise is calculated.
 *
 * Dispatched once per line (a product on its page, an order item, an item
 * of a shipment), with the event class as the event name. Change the
 * inputs in place: give the line the calendar, time zone and cutoff of the
 * warehouse it ships from, mark it backordered, change its lead or transit
 * time, or withhold its promise.
 *
 * Whatever a subscriber reads must be added as a cacheable dependency of
 * the event, so that pages showing the promise are invalidated with it. A
 * subscriber that varies by customer must add the matching cache context,
 * and must not vary for anonymous visitors on sites that use Drupal's
 * internal page cache, which ignores cache contexts.
 *
 * Commerce Stock's backorder check is itself a subscriber, at priority 100,
 * so a subscriber at the default priority sees and can override it.
 */
final class PromiseInputsEvent extends Event implements RefinableCacheableDependencyInterface {

  use RefinableCacheableDependencyTrait;

  /**
   * Constructs the event.
   *
   * @param \Drupal\commerce_delivery_promise\Model\PromiseInputs $inputs
   *   The line's inputs, to change in place.
   * @param \Drupal\commerce_delivery_promise\Model\PromiseContext $context
   *   What the promise is calculated for.
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy the inputs come from.
   */
  public function __construct(
    public readonly PromiseInputs $inputs,
    public readonly PromiseContext $context,
    public readonly PromisePolicyInterface $policy,
  ) {}

}
