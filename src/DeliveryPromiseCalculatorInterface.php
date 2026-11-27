<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise;

use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\commerce_delivery_promise\Model\PromiseContext;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Calculates delivery promises: when an order ships and when it arrives.
 *
 * This is the module's public API. Get it from the container as
 * 'commerce_delivery_promise.calculator' or by autowiring this interface.
 *
 * Every method returns a PromiseResult, never NULL and never throwing for a
 * configuration problem: a store without a policy, an item without a known
 * backorder time or an unusable calendar gives a result without a timeline
 * and with a reason, and calendar errors are logged. Results carry the
 * cacheability of everything they were calculated from; a render array
 * built from one also needs a max-age (see
 * PromiseTimeline::secondsUntilChange()), and a page that may be cached for
 * anonymous visitors must compute the time-dependent text in the browser,
 * as the module's own displays do.
 *
 * $at is the instant the order would be placed; it defaults to now. Dates
 * in results are calendar dates; deadlines are instants.
 */
interface DeliveryPromiseCalculatorInterface {

  /**
   * Calculates the promise for buying a purchasable entity.
   *
   * @param \Drupal\commerce\PurchasableEntityInterface $entity
   *   The product variation or other purchasable entity.
   * @param \Drupal\commerce_store\Entity\StoreInterface|null $store
   *   The store; NULL picks it as Commerce's add to cart form does: the
   *   product's only store, or the current store when it sells the product
   *   (which adds the "store" cache context).
   * @param string $quantity
   *   The quantity, as a numeric string; it decides whether stock covers it.
   * @param \DateTimeInterface|null $at
   *   When the order would be placed; NULL for now.
   * @param \Drupal\Core\Session\AccountInterface|null $customer
   *   The customer; NULL for the current user.
   * @param string $purpose
   *   One of the PromiseContext::PURPOSE_* constants.
   */
  public function forPurchasable(PurchasableEntityInterface $entity, ?StoreInterface $store = NULL, string $quantity = '1', ?\DateTimeInterface $at = NULL, ?AccountInterface $customer = NULL, string $purpose = PromiseContext::PURPOSE_DISPLAY): PromiseResult;

  /**
   * Calculates the promise for one order item, with the default transit.
   */
  public function forOrderItem(OrderItemInterface $order_item, ?\DateTimeInterface $at = NULL, string $purpose = PromiseContext::PURPOSE_DISPLAY): PromiseResult;

  /**
   * Calculates the promise for a cart or order as a whole.
   *
   * With Commerce Shipping and shipments on the order, the order's result
   * combines its shipments', each with its shipping method's transit time,
   * and each shipment's result holds its items'. Otherwise the order's
   * result combines its items', with the default transit time. Items whose
   * product variation type the policy leaves out are skipped.
   */
  public function forOrder(OrderInterface $order, ?\DateTimeInterface $at = NULL, string $purpose = PromiseContext::PURPOSE_DISPLAY): PromiseResult;

  /**
   * Calculates the promise for a shipment (Commerce Shipping).
   *
   * @param \Drupal\Core\Entity\EntityInterface $shipment
   *   A commerce_shipment entity.
   * @param \DateTimeInterface|null $at
   *   When the order would be placed; NULL for now.
   * @param \Drupal\Core\Entity\EntityInterface|null $shipping_method
   *   A commerce_shipping_method entity to use instead of the shipment's own,
   *   for example to estimate each shipping rate on offer.
   * @param string $purpose
   *   One of the PromiseContext::PURPOSE_* constants.
   *
   * @throws \InvalidArgumentException
   *   When $shipment is not a commerce_shipment entity.
   */
  public function forShipment(EntityInterface $shipment, ?\DateTimeInterface $at = NULL, ?EntityInterface $shipping_method = NULL, string $purpose = PromiseContext::PURPOSE_DISPLAY): PromiseResult;

  /**
   * Calculates a promise with a given policy, saved or not.
   *
   * For previews: what would a customer of this store be promised if they
   * ordered at this instant?
   *
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy, which need not be saved.
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   * @param \DateTimeInterface $at
   *   When the order would be placed.
   * @param \Drupal\commerce\PurchasableEntityInterface|null $entity
   *   A purchasable entity, or NULL for an item with no lead time.
   * @param string $quantity
   *   The quantity.
   * @param \Drupal\Core\Entity\EntityInterface|null $shipping_method
   *   A commerce_shipping_method entity, or NULL for the default transit.
   */
  public function simulate(PromisePolicyInterface $policy, StoreInterface $store, \DateTimeInterface $at, ?PurchasableEntityInterface $entity = NULL, string $quantity = '1', ?EntityInterface $shipping_method = NULL): PromiseResult;

  /**
   * Returns the policy that applies to a store, or NULL.
   *
   * The first enabled policy by weight whose stores include this one, or
   * that lists no stores.
   */
  public function resolvePolicy(StoreInterface $store): ?PromisePolicyInterface;

  /**
   * Returns the time zone a store's cutoffs and "today" are read in.
   *
   * The store's own zone; the site's default zone when the store has none
   * that PHP knows. Never the current user's, which is what PHP's default
   * zone is in Drupal.
   *
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   */
  public function storeTimezone(StoreInterface $store): \DateTimeZone;

}
