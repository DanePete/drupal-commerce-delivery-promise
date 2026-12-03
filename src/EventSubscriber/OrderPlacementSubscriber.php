<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\EventSubscriber;

use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\commerce_delivery_promise\Model\PromiseContext;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\commerce_delivery_promise\Model\PromiseSegment;
use Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem;
use Drupal\commerce_delivery_promise\Render\PromiseRenderer;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Stores the promise on an order as it is placed, once and for good.
 *
 * The promise is calculated for the order's placed time, which Commerce sets
 * earlier in the same transition, so an order placed at 13:59:59 keeps the
 * same-day promise even if the save finishes after the cutoff. It is
 * written into the order before the order is saved, in the same save, so
 * there is no second save and no window in which the order exists without
 * it. An order that already holds a promise is never recalculated: later
 * policy, calendar or stock changes, a re-placed order or another
 * transition cannot rewrite what the customer was told. A promise belongs
 * to the order if it was stored for the order's own placed time; a copy of a
 * placed order (a reorder or clone module) carries the original's promise
 * but gets a placed time of its own, so it is promised afresh.
 *
 * Placing an order never fails because of a promise: an error is logged and
 * the order is placed without one.
 */
final class OrderPlacementSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface $calculator
   *   Calculates the promise.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Supplies the time when the order has no placed time.
   * @param \Psr\Log\LoggerInterface $logger
   *   Records orders placed without a promise.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   Tells the customer when the stored promise is not the one shown.
   * @param \Drupal\commerce_delivery_promise\Render\PromiseRenderer $renderer
   *   Formats the dates of that message.
   */
  public function __construct(
    protected DeliveryPromiseCalculatorInterface $calculator,
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.commerce_delivery_promise')]
    protected LoggerInterface $logger,
    protected MessengerInterface $messenger,
    protected PromiseRenderer $renderer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After Commerce's TimestampEventSubscriber (priority 0) sets the
    // placed time, and before the order is saved.
    return ['commerce_order.place.pre_transition' => ['onPlace', -50]];
  }

  /**
   * Calculates and stores the promise.
   */
  public function onPlace(WorkflowTransitionEvent $event): void {
    $order = $event->getEntity();
    if (!$order instanceof OrderInterface || !$order->hasField(StoredPromises::FIELD_NAME)) {
      return;
    }
    $placed = $order->getPlacedTime() ?: $this->time->getRequestTime();
    // What checkout last showed, if it did; only needed for this placement.
    $shown = $order->getData(StoredPromises::SHOWN_KEY);
    $order->unsetData(StoredPromises::SHOWN_KEY);
    if (StoredPromises::hasPromise($order)) {
      if (StoredPromises::placedTime($order) === (int) $placed) {
        // Its own, stored when it was first placed.
        return;
      }
      // Copied from another order: what that customer was told is not what
      // this one will be. Promised afresh, or with none.
      $order->set(StoredPromises::FIELD_NAME, []);
    }
    try {
      $result = $this->calculator->forOrder($order, new \DateTimeImmutable('@' . $placed), PromiseContext::PURPOSE_PLACEMENT);
      $values = $this->values($result, (int) $placed);
    }
    catch (\Throwable $e) {
      $this->logger->error('Order @order was placed without a delivery promise because calculating it failed: @class: @message', [
        '@order' => $order->id(),
        '@class' => get_class($e),
        '@message' => $e->getMessage(),
      ]);
      return;
    }
    if (is_string($shown) && $shown !== '') {
      $this->tellIfChanged($order, $result, $shown);
    }
    if ($values === []) {
      if ($result->getReason() !== PromiseResult::REASON_NO_POLICY && $result->getReason() !== PromiseResult::REASON_EMPTY) {
        $this->logger->notice('Order @order was placed without a delivery promise: @reason.', [
          '@order' => $order->id(),
          '@reason' => (string) $result->getReason(),
        ]);
      }
      return;
    }
    $order->set(StoredPromises::FIELD_NAME, $values);
  }

  /**
   * Tells the customer when the order is promised other than checkout said.
   *
   * Checkout checks the promise when the customer completes the step that
   * shows it, but the order can be placed in a later request: the payment
   * step, or an offsite gateway's return or notification. A cutoff can pass
   * in between, or the last unit in stock can go to someone else. The
   * stored promise is the one for the instant the order was placed, so the
   * customer is told it changed, with the new dates, on the next page they
   * see (the completion page).
   */
  protected function tellIfChanged(OrderInterface $order, PromiseResult $result, string $shown): void {
    $segment = $result->getTimeline()?->current();
    // Compared as checkout described it: with the parts when it listed them.
    $now = str_contains($shown, ';') ? StoredPromises::resultSignature($result) : StoredPromises::signature($segment);
    if ($now === $shown) {
      return;
    }
    $this->logger->notice('Order @order was placed with another delivery promise than checkout showed: @shown, now @now.', [
      '@order' => $order->id(),
      '@shown' => $shown,
      '@now' => $now ?: (string) $result->getReason(),
    ]);
    if ($segment !== NULL && str_starts_with($shown, StoredPromises::signature($segment) . ';')) {
      // The order's promise stands; one of the parts listed beside it moved.
      $this->messenger->addWarning(new TranslatableMarkup('The delivery estimate of some items changed while your order was being placed. The order as a whole is promised as it was shown.'));
      return;
    }
    if ($segment === NULL) {
      $this->messenger->addWarning(new TranslatableMarkup('The delivery estimate changed while your order was being placed, and no delivery date can be promised for it now.'));
      return;
    }
    $format = $this->renderer->storedDateFormat($order, new CacheableMetadata());
    $args = ['@ship' => $this->renderer->formatDate($segment->shipDate, $format)];
    if ($segment->deliveryEarliest === NULL || $segment->deliveryLatest === NULL) {
      $this->messenger->addWarning(new TranslatableMarkup('The delivery estimate changed while your order was being placed: it now ships on @ship.', $args));
      return;
    }
    if ($segment->deliveryEarliest->equals($segment->deliveryLatest)) {
      $this->messenger->addWarning(new TranslatableMarkup('The delivery estimate changed while your order was being placed: it now ships on @ship and arrives on @date.', $args + [
        '@date' => $this->renderer->formatDate($segment->deliveryEarliest, $format),
      ]));
      return;
    }
    $this->messenger->addWarning(new TranslatableMarkup('The delivery estimate changed while your order was being placed: it now ships on @ship and arrives between @earliest and @latest.', $args + [
      '@earliest' => $this->renderer->formatDate($segment->deliveryEarliest, $format),
      '@latest' => $this->renderer->formatDate($segment->deliveryLatest, $format),
    ]));
  }

  /**
   * Turns a result tree into field values, the whole order first.
   *
   * @return list<array<string, mixed>>
   *   The field values: the order, then each shipment, then each order item
   *   once, even when its quantity is split across shipments.
   */
  protected function values(PromiseResult $result, int $placed): array {
    $common = [
      'placed' => $placed,
      'calculated' => $this->time->getCurrentTime(),
      'policy' => $result->policy?->id(),
    ];
    $values = [];
    $timeline = $result->getTimeline();
    if ($timeline !== NULL) {
      $values[] = DeliveryPromiseItem::valuesFromSegment(DeliveryPromiseItem::SCOPE_ORDER, NULL, $timeline->current(), $common + [
        'timezone' => $timeline->timezone->getName(),
      ]);
    }
    // Order items by ID, each with the segments it is promised in: one when
    // the item ships in one piece, several when its quantity is split.
    $items = [];
    foreach ($result->getChildren() as $key => $child) {
      [$scope, $id] = explode(':', $key, 2) + [1 => ''];
      if (!ctype_digit($id)) {
        continue;
      }
      if ($scope === DeliveryPromiseItem::SCOPE_ORDER_ITEM) {
        $this->collectItem($items, (int) $id, NULL, $child);
        continue;
      }
      if ($scope !== DeliveryPromiseItem::SCOPE_SHIPMENT) {
        continue;
      }
      $shipment_timeline = $child->getTimeline();
      if ($shipment_timeline !== NULL) {
        $values[] = DeliveryPromiseItem::valuesFromSegment($scope, (int) $id, $shipment_timeline->current(), $common);
      }
      foreach ($child->getChildren() as $item_key => $item_result) {
        [$item_scope, $item_id] = explode(':', $item_key, 2) + [1 => ''];
        if ($item_scope === DeliveryPromiseItem::SCOPE_ORDER_ITEM && ctype_digit($item_id)) {
          $this->collectItem($items, (int) $item_id, (int) $id, $item_result);
        }
      }
    }
    foreach ($items as $id => $parts) {
      $values[] = $this->itemValues($id, $parts, $common);
    }
    return $values;
  }

  /**
   * Collects the results an order item is promised in.
   *
   * @param array<int, list<array{shipment: int|null, result: \Drupal\commerce_delivery_promise\Model\PromiseResult}>> $items
   *   The collection, by order item ID.
   * @param int $id
   *   The order item ID.
   * @param int|null $shipment
   *   The shipment ID, or NULL when the order has no shipments.
   * @param \Drupal\commerce_delivery_promise\Model\PromiseResult $result
   *   The item's result for that shipment.
   */
  protected function collectItem(array &$items, int $id, ?int $shipment, PromiseResult $result): void {
    if ($result->getTimeline() !== NULL) {
      $items[$id][] = ['shipment' => $shipment, 'result' => $result];
    }
  }

  /**
   * Builds the one stored promise of an order item.
   *
   * An item whose quantity ships in several shipments is promised as a
   * whole only when its last part is: the latest ship date and delivery
   * window of its parts, and the earliest cutoff among them. The shipments
   * it is in are kept with the inputs.
   *
   * @param int $id
   *   The order item ID.
   * @param list<array{shipment: int|null, result: \Drupal\commerce_delivery_promise\Model\PromiseResult}> $parts
   *   The results the item is promised in.
   * @param array<string, mixed> $common
   *   Data stored with every value.
   *
   * @return array<string, mixed>
   *   The field values.
   */
  protected function itemValues(int $id, array $parts, array $common): array {
    $segments = [];
    $shipments = [];
    foreach ($parts as $part) {
      $segments[] = $part['result']->getTimeline()?->current();
      if ($part['shipment'] !== NULL) {
        $shipments[] = $part['shipment'];
      }
    }
    $segments = array_values(array_filter($segments));
    $segment = array_reduce(array_slice($segments, 1), static function (PromiseSegment $carry, PromiseSegment $next): PromiseSegment {
      return new PromiseSegment(
        $carry->deadline <= $next->deadline ? $carry->deadline : $next->deadline,
        $carry->receivedDate->isAfter($next->receivedDate) ? $carry->receivedDate : $next->receivedDate,
        $carry->shipDate->isAfter($next->shipDate) ? $carry->shipDate : $next->shipDate,
        self::later($carry->deliveryEarliest, $next->deliveryEarliest),
        self::later($carry->deliveryLatest, $next->deliveryLatest),
        $carry->backordered || $next->backordered,
      );
    }, $segments[0]);
    $data = $common;
    $inputs = $parts[0]['result']->inputs;
    if ($inputs !== NULL) {
      $data['inputs'] = $inputs->toArray();
    }
    if ($shipments !== []) {
      $data['shipments'] = $shipments;
    }
    return DeliveryPromiseItem::valuesFromSegment(DeliveryPromiseItem::SCOPE_ORDER_ITEM, $id, $segment, $data);
  }

  /**
   * Returns the later of two dates, either of which may be missing.
   */
  private static function later(?CalendarDate $a, ?CalendarDate $b): ?CalendarDate {
    if ($a === NULL || $b === NULL) {
      return NULL;
    }
    return $a->isAfter($b) ? $a : $b;
  }

}
