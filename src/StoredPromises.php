<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise;

use Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem;
use Drupal\commerce_order\Entity\OrderInterface;

/**
 * Reads the promises stored on an order when it was placed.
 *
 * Everything shown for a placed order (the order pages, shipment displays,
 * tokens in emails) reads from here and never recalculates, so later
 * changes to policies, calendars or stock cannot rewrite what a customer
 * was told.
 */
final class StoredPromises {

  /**
   * The order's base field that holds the promises.
   */
  public const FIELD_NAME = 'delivery_promise';

  /**
   * Returns the order-wide promise, or NULL when none was stored.
   */
  public static function forOrder(OrderInterface $order): ?DeliveryPromiseItem {
    return self::find($order, DeliveryPromiseItem::SCOPE_ORDER, NULL);
  }

  /**
   * Returns a shipment's stored promise, or NULL.
   */
  public static function forShipment(OrderInterface $order, int $shipment_id): ?DeliveryPromiseItem {
    return self::find($order, DeliveryPromiseItem::SCOPE_SHIPMENT, $shipment_id);
  }

  /**
   * Returns an order item's stored promise, or NULL.
   *
   * One promise per item, even when its quantity ships in several
   * shipments: the item is promised when its last part is, and the
   * shipments it is in are listed in the promise's data.
   */
  public static function forOrderItem(OrderInterface $order, int $order_item_id): ?DeliveryPromiseItem {
    return self::find($order, DeliveryPromiseItem::SCOPE_ORDER_ITEM, $order_item_id);
  }

  /**
   * Returns every stored promise of a scope.
   *
   * @return list<\Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem>
   *   The items, in stored order.
   */
  public static function all(OrderInterface $order, ?string $scope = NULL): array {
    if (!$order->hasField(self::FIELD_NAME)) {
      return [];
    }
    $items = [];
    foreach ($order->get(self::FIELD_NAME) as $item) {
      if ($item instanceof DeliveryPromiseItem && !$item->isEmpty() && ($scope === NULL || $item->getScope() === $scope)) {
        $items[] = $item;
      }
    }
    return $items;
  }

  /**
   * Returns whether a promise was stored on the order.
   */
  public static function hasPromise(OrderInterface $order): bool {
    return self::all($order) !== [];
  }

  /**
   * Returns the placed time the stored promises were calculated for.
   *
   * A promise belongs to the order it was stored on only when this is the
   * order's own placed time; a copy of a placed order carries the original's
   * promises but not its placed time.
   */
  public static function placedTime(OrderInterface $order): ?int {
    foreach (self::all($order) as $item) {
      $placed = $item->getData()['placed'] ?? NULL;
      if (is_numeric($placed)) {
        return (int) $placed;
      }
    }
    return NULL;
  }

  /**
   * Finds one stored promise.
   */
  private static function find(OrderInterface $order, string $scope, ?int $target_id): ?DeliveryPromiseItem {
    foreach (self::all($order, $scope) as $item) {
      if ($item->getTargetId() === $target_id) {
        return $item;
      }
    }
    return NULL;
  }

}
