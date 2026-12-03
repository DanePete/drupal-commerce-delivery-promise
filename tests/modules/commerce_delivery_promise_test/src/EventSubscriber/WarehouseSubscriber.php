<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise_test\EventSubscriber;

use Drupal\commerce_delivery_promise\Event\PromiseAlterEvent;
use Drupal\commerce_delivery_promise\Event\PromiseInputsEvent;
use Drupal\commerce_delivery_promise\Model\PromiseInputs;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\State\StateInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * A made-up ERP that ships SKUs from different warehouses.
 *
 * Tests store, under the state key "commerce_delivery_promise_test.erp", a
 * map of SKU prefixes to warehouse settings (calendar, timezone, cutoff,
 * handling, backordered), a list of SKUs whose promise the ERP withholds,
 * a max-age for answers that must not be cached (a live stock lookup), and
 * a flag that makes it throw, as a real ERP client can. This is the
 * per-warehouse logic the inputs event exists for.
 */
final class WarehouseSubscriber implements EventSubscriberInterface {

  /**
   * The state key.
   */
  public const STATE = 'commerce_delivery_promise_test.erp';

  /**
   * The state key of the number of lines calculated.
   */
  public const COUNT = 'commerce_delivery_promise_test.calculations';

  /**
   * The state key of the number of order lines calculated.
   *
   * Lines of an order, as the checkout pane and the cart form calculate them,
   * apart from the product pages and order summaries' per-product promises.
   */
  public const COUNT_ORDER = 'commerce_delivery_promise_test.order_calculations';

  /**
   * The cache tag of the made-up ERP's data.
   */
  public const TAG = 'commerce_delivery_promise_test:erp';

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   Holds the warehouse settings.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      PromiseInputsEvent::class => 'onInputs',
      PromiseAlterEvent::class => 'onAlter',
    ];
  }

  /**
   * Gives each line its warehouse's calendar, time zone and cutoff.
   */
  public function onInputs(PromiseInputsEvent $event): void {
    // Counts calculations, so a test can tell where a page makes them.
    $this->state->set(self::COUNT, (int) $this->state->get(self::COUNT, 0) + 1);
    if ($event->context->orderItem !== NULL) {
      $this->state->set(self::COUNT_ORDER, (int) $this->state->get(self::COUNT_ORDER, 0) + 1);
    }
    $erp = $this->state->get(self::STATE, []);
    $entity = $event->context->purchasable;
    if (!is_array($erp) || !$entity instanceof ProductVariationInterface) {
      return;
    }
    $event->addCacheTags([self::TAG]);
    if (isset($erp['max_age'])) {
      $event->mergeCacheMaxAge((int) $erp['max_age']);
    }
    if (!empty($erp['fail'])) {
      throw new \RuntimeException('The made-up ERP is down.');
    }
    foreach ($erp['warehouses'] ?? [] as $prefix => $warehouse) {
      if (!str_starts_with((string) $entity->getSku(), (string) $prefix)) {
        continue;
      }
      if (isset($warehouse['calendar'])) {
        $event->inputs->setCalendarId($warehouse['calendar']);
      }
      if (isset($warehouse['timezone'])) {
        $event->inputs->setTimezone(new \DateTimeZone($warehouse['timezone']));
      }
      if (isset($warehouse['cutoff'])) {
        $event->inputs->setCutoffMinutes(PromiseInputs::parseTime($warehouse['cutoff']));
      }
      if (isset($warehouse['handling'])) {
        $event->inputs->setHandlingDays((int) $warehouse['handling']);
      }
      if (isset($warehouse['backordered'])) {
        $event->inputs->setBackordered((bool) $warehouse['backordered']);
      }
    }
  }

  /**
   * Withholds the promise of SKUs the ERP cannot promise.
   */
  public function onAlter(PromiseAlterEvent $event): void {
    $erp = $this->state->get(self::STATE, []);
    $entity = $event->context->purchasable;
    if (!is_array($erp) || !$entity instanceof ProductVariationInterface || $event->result->subject === 'order' || $event->result->subject === 'shipment') {
      return;
    }
    $event->result->addCacheTags([self::TAG]);
    if (in_array($entity->getSku(), $erp['withhold'] ?? [], TRUE)) {
      $event->result->setTimeline(NULL, 'erp_unavailable');
    }
  }

}
