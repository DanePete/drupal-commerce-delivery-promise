<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Model;

use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * What a promise is being calculated for, handed to event subscribers.
 *
 * The purpose lets a subscriber decide how hard to try: a product page
 * shown to thousands of visitors should not wait for an ERP, while the
 * promise stored on a placed order may be worth a live lookup.
 */
final class PromiseContext {

  /**
   * Shown on a page: product, cart or checkout.
   */
  public const PURPOSE_DISPLAY = 'display';

  /**
   * Stored on an order as it is placed.
   */
  public const PURPOSE_PLACEMENT = 'placement';

  /**
   * Asked for by an administrator, in the policy preview or with Drush.
   */
  public const PURPOSE_SIMULATION = 'simulation';

  /**
   * Constructs the context.
   *
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store the order is placed in.
   * @param \DateTimeImmutable $at
   *   The instant the order is (or would be) placed.
   * @param \Drupal\Core\Session\AccountInterface $customer
   *   The customer.
   * @param string $purpose
   *   One of the PURPOSE_* constants.
   * @param \Drupal\commerce\PurchasableEntityInterface|null $purchasable
   *   The purchasable entity of the line, when the promise is for one line.
   * @param string $quantity
   *   The quantity of the line, as a numeric string.
   * @param \Drupal\commerce_order\Entity\OrderItemInterface|null $orderItem
   *   The order item, when the line is one.
   * @param \Drupal\commerce_order\Entity\OrderInterface|null $order
   *   The order or cart, when there is one.
   * @param \Drupal\Core\Entity\EntityInterface|null $shipment
   *   The commerce_shipment entity the line ships in, when Commerce Shipping
   *   is installed and the order has shipments.
   * @param \Drupal\Core\Entity\EntityInterface|null $shippingMethod
   *   The commerce_shipping_method entity, when known.
   */
  public function __construct(
    public readonly StoreInterface $store,
    public readonly \DateTimeImmutable $at,
    public readonly AccountInterface $customer,
    public readonly string $purpose = self::PURPOSE_DISPLAY,
    public readonly ?PurchasableEntityInterface $purchasable = NULL,
    public readonly string $quantity = '1',
    public readonly ?OrderItemInterface $orderItem = NULL,
    public readonly ?OrderInterface $order = NULL,
    public readonly ?EntityInterface $shipment = NULL,
    public readonly ?EntityInterface $shippingMethod = NULL,
  ) {
    if (!in_array($purpose, [self::PURPOSE_DISPLAY, self::PURPOSE_PLACEMENT, self::PURPOSE_SIMULATION], TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unknown promise purpose "%s".', $purpose));
    }
  }

  /**
   * Returns a copy for one line of an order or shipment.
   */
  public function forLine(?PurchasableEntityInterface $purchasable, string $quantity, ?OrderItemInterface $order_item): self {
    return new self($this->store, $this->at, $this->customer, $this->purpose, $purchasable, $quantity, $order_item, $this->order, $this->shipment, $this->shippingMethod);
  }

  /**
   * Returns a copy for a shipment.
   */
  public function forShipment(?EntityInterface $shipment, ?EntityInterface $shipping_method): self {
    return new self($this->store, $this->at, $this->customer, $this->purpose, $this->purchasable, $this->quantity, $this->orderItem, $this->order, $shipment, $shipping_method);
  }

}
