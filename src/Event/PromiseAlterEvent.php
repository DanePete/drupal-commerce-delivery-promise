<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Event;

use Drupal\commerce_delivery_promise\Model\PromiseContext;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\Component\EventDispatcher\Event;

/**
 * Lets modules change a calculated promise.
 *
 * Dispatched for every result: each line, then each shipment and the whole
 * order or cart, which are combined from the lines already altered. Use it
 * to replace dates with ones an external system supplies, add a buffer day,
 * or withhold a promise: call $event->result->setTimeline().
 *
 * Results are cacheable dependencies: add whatever the change depends on
 * with $event->result->addCacheableDependency().
 */
final class PromiseAlterEvent extends Event {

  /**
   * Constructs the event.
   *
   * @param \Drupal\commerce_delivery_promise\Model\PromiseResult $result
   *   The result, to change in place.
   * @param \Drupal\commerce_delivery_promise\Model\PromiseContext $context
   *   What the promise is calculated for.
   */
  public function __construct(
    public readonly PromiseResult $result,
    public readonly PromiseContext $context,
  ) {}

}
