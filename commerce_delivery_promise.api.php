<?php

/**
 * @file
 * Hooks and events provided by the Commerce Delivery Promise module.
 *
 * The module invokes no hooks. Extend it in these ways instead:
 * - Subscribe to \Drupal\commerce_delivery_promise\Event\PromiseInputsEvent
 *   to change one line's inputs before its promise is calculated: the
 *   calendar, time zone and cutoff of the warehouse it ships from, its lead
 *   and transit time, whether it is backordered, or to withhold its promise.
 * - Subscribe to \Drupal\commerce_delivery_promise\Event\PromiseAlterEvent to
 *   change or withhold a calculated promise, for a line, a shipment or a
 *   whole cart or order.
 * - Ask for promises through the 'commerce_delivery_promise.calculator'
 *   service (DeliveryPromiseCalculatorInterface), and render them with
 *   'commerce_delivery_promise.renderer'.
 * - Read what was promised on a placed order with
 *   \Drupal\commerce_delivery_promise\StoredPromises.
 * - Override the templates commerce-delivery-promise.html.twig,
 *   commerce-delivery-promise-summary.html.twig and
 *   commerce-delivery-promise-stored.html.twig. Keep the data-delivery-promise
 *   attributes the countdown script relies on.
 */

declare(strict_types=1);

/**
 * @defgroup commerce_delivery_promise_events Commerce Delivery Promise events
 * @{
 * Events dispatched by the Commerce Delivery Promise module.
 *
 * Both events are named by their classes. Register a subscriber as a service
 * tagged event_subscriber, or with autoconfigure: true.
 *
 * PromiseInputsEvent fires once per line: a product on its page, an order
 * item, an item of a shipment. This subscriber gives each line the cutoff,
 * time zone and business calendar of the warehouse an ERP says it ships
 * from, and marks it backordered when that warehouse cannot cover the
 * quantity:
 * @code
 * namespace Drupal\acme_erp\EventSubscriber;
 *
 * use Drupal\acme_erp\ErpClientInterface;
 * use Drupal\commerce_delivery_promise\Event\PromiseInputsEvent;
 * use Drupal\commerce_delivery_promise\Model\PromiseContext;
 * use Drupal\commerce_delivery_promise\Model\PromiseInputs;
 * use Drupal\commerce_product\Entity\ProductVariationInterface;
 * use Symfony\Component\EventDispatcher\EventSubscriberInterface;
 *
 * final class WarehouseSubscriber implements EventSubscriberInterface {
 *
 *   public function __construct(protected ErpClientInterface $erp) {}
 *
 *   public static function getSubscribedEvents(): array {
 *     return [PromiseInputsEvent::class => 'onInputs'];
 *   }
 *
 *   public function onInputs(PromiseInputsEvent $event): void {
 *     $variation = $event->context->purchasable;
 *     if (!$variation instanceof ProductVariationInterface) {
 *       return;
 *     }
 *     // A product page should never wait on a slow ERP; use the cached
 *     // answer there and ask live only when the order is placed.
 *     $live = $event->context->purpose === PromiseContext::PURPOSE_PLACEMENT;
 *     $warehouse = $this->erp->warehouseFor($variation->getSku(), $live);
 *     if ($warehouse === NULL) {
 *       $event->inputs->withhold('erp_no_warehouse');
 *       return;
 *     }
 *     $event->inputs
 *       // One business_calendar entity per warehouse, with its holidays.
 *       ->setCalendarId($warehouse->calendarId)
 *       ->setTimezone(new \DateTimeZone($warehouse->timezone))
 *       ->setCutoffMinutes(PromiseInputs::parseTime($warehouse->cutoff))
 *       ->setBackordered($warehouse->available < (float) $event->context->quantity);
 *     // Pages showing the promise are refreshed when this tag is
 *     // invalidated.
 *     $event->addCacheTags(['acme_erp_warehouse:' . $warehouse->id]);
 *   }
 *
 * }
 * @endcode
 *
 * Whatever a subscriber reads must be added as a cacheable dependency of the
 * event. If it varies by customer, add the matching cache context, and do
 * not vary for anonymous visitors on sites using Drupal's internal page
 * cache, which ignores cache contexts. An answer that holds only for a
 * while gets that max-age; one that must not be cached at all (a live
 * lookup that nothing invalidates) gets max-age 0, and anonymous pages that
 * show it are then kept by no cache. Commerce Stock's backorder check is a
 * subscriber at priority 100, so one at the default priority sees and can
 * override it.
 *
 * A subscriber that throws, because an ERP is down, never takes a page with
 * it: when a promise is displayed or simulated the exception is logged once
 * per request and the line gets no promise (reason subscriber_error), with
 * the cache tags it added before failing, so fixing its data refreshes the
 * page. When an order is being placed the exception reaches the placement
 * subscriber, which logs it and places the order without a promise.
 *
 * PromiseAlterEvent fires for every result: each line, then each shipment
 * and the whole cart or order, which are combined from the lines already
 * altered. This subscriber withholds the promise of items the ERP cannot
 * confirm when the order is placed:
 * @code
 * public function onAlter(PromiseAlterEvent $event): void {
 *   if ($event->result->subject !== 'order_item' || $event->context->purpose !== PromiseContext::PURPOSE_PLACEMENT) {
 *     return;
 *   }
 *   if (!$this->erp->canPromise($event->context->orderItem)) {
 *     $event->result->setTimeline(NULL, 'erp_unconfirmed');
 *   }
 * }
 * @endcode
 *
 * A whole is promised only when every line is, so withholding one line's
 * promise withholds the cart's; the cart then lists the lines that do have
 * one.
 * @}
 */
