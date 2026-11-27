<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\EventSubscriber;

use Drupal\commerce\Context;
use Drupal\commerce_delivery_promise\Event\PromiseInputsEvent;
use Drupal\commerce_stock\StockServiceManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Marks lines backordered when Commerce Stock cannot cover their quantity.
 *
 * Registered only when Commerce Stock is installed. It asks the stock
 * service configured for the product, in the locations that service makes
 * available to the customer and store, and compares the available level
 * with what the order takes of the product. Stock is decremented after an
 * order is placed, so at placement the units being bought still count as
 * available: buying the last one is not a backorder.
 *
 * It runs at priority 100 so that a site's own subscriber at the default
 * priority can see and override its answer.
 */
final class StockSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\commerce_stock\StockServiceManagerInterface $stockServiceManager
   *   Finds each product's stock service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Reads which stock service each product type uses.
   */
  public function __construct(
    #[Autowire(service: 'commerce_stock.service_manager')]
    protected StockServiceManagerInterface $stockServiceManager,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [PromiseInputsEvent::class => ['onInputs', 100]];
  }

  /**
   * Sets the backorder flag from the stock level.
   */
  public function onInputs(PromiseInputsEvent $event): void {
    $entity = $event->context->purchasable;
    if ($entity === NULL || $entity->isNew()) {
      return;
    }
    // Changing a product type's stock service changes the answer; stock
    // transactions invalidate the product's own cache tags, which the
    // result already carries.
    $event->addCacheableDependency($this->configFactory->get('commerce_stock.service_manager'));
    $service = $this->stockServiceManager->getService($entity);
    $checker = $service->getStockChecker();
    try {
      $always = $checker->getIsAlwaysInStock($entity);
    }
    catch (\InvalidArgumentException) {
      // Commerce Stock's local checker reads a field that only its own
      // module adds; a product without it is not "always in stock".
      $always = FALSE;
    }
    if ($always) {
      $event->inputs->setBackordered(FALSE);
      return;
    }
    $context = new Context($event->context->customer, $event->context->store, $event->context->at->getTimestamp());
    $locations = $service->getConfiguration()->getAvailabilityLocations($context, $entity);
    $available = (float) $checker->getTotalAvailableStockLevel($entity, $locations);
    $event->inputs->setBackordered($available < $this->needed($event));
  }

  /**
   * Returns how much of the product the line's order takes in all.
   *
   * A line is compared with what the whole order needs of its product, not
   * with its own quantity: two lines of the same product, or one line split
   * across shipments, can each be covered by the stock while the order is
   * not.
   */
  protected function needed(PromiseInputsEvent $event): float {
    $needed = (float) $event->context->quantity;
    $order = $event->context->order;
    $purchasable = $event->context->purchasable;
    if ($order === NULL || $purchasable === NULL) {
      return $needed;
    }
    $total = 0.0;
    foreach ($order->getItems() as $item) {
      $other = $item->getPurchasedEntity();
      if ($other !== NULL && $other->getEntityTypeId() === $purchasable->getEntityTypeId() && $other->id() == $purchasable->id()) {
        $total += (float) $item->getQuantity();
      }
    }
    return max($needed, $total);
  }

}
