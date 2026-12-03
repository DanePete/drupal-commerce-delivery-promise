<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\commerce_delivery_promise\Model\PromiseContext;
use Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\commerce_store\StoreStorageInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands to explain and audit delivery promises.
 */
final class DeliveryPromiseCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Orders loaded at a time by the audit.
   */
  private const AUDIT_CHUNK = 100;

  /**
   * Constructs the commands.
   *
   * @param \Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface $calculator
   *   Calculates promises.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads variations, stores and orders.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Supplies "now" and "today".
   */
  public function __construct(
    protected DeliveryPromiseCalculatorInterface $calculator,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
  ) {
    parent::__construct();
  }

  /**
   * Explains the promise for a product variation, deadline by deadline.
   *
   * @param string $variation
   *   The variation's ID or SKU.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'delivery-promise:explain', aliases: ['dp-explain'])]
  #[CLI\Argument(name: 'variation', description: 'The product variation ID or SKU.')]
  #[CLI\Option(name: 'store', description: 'The store ID; defaults to the product\'s only store or the default store.')]
  #[CLI\Option(name: 'at', description: 'When the order would be placed, such as "2026-12-24 13:30", in the store\'s time zone; defaults to now.')]
  #[CLI\Option(name: 'quantity', description: 'The quantity, which decides whether stock covers it.')]
  #[CLI\FieldLabels(labels: [
    'deadline' => 'Ordered before',
    'received' => 'Received',
    'ship' => 'Ships',
    'earliest' => 'Arrives from',
    'latest' => 'Arrives by',
    'backordered' => 'Backordered',
  ])]
  #[CLI\Usage(name: 'drush delivery-promise:explain ACME-TEE-M', description: 'The next deadlines for SKU ACME-TEE-M and what an order before each gets.')]
  #[CLI\Usage(name: 'drush dp-explain 12 --at="2026-12-24 13:30" --format=json', description: 'The same for variation 12, ordered on Christmas Eve, as JSON.')]
  public function explain(
    string $variation,
    array $options = ['store' => NULL, 'at' => NULL, 'quantity' => '1', 'format' => 'table'],
  ): RowsOfFields {
    $entity = $this->loadVariation($variation);
    $store = $this->store($entity, $options['store'] ?? NULL);
    $timezone = $this->calculator->storeTimezone($store);
    $at = $this->instant($options['at'] ?? NULL, $timezone);
    $quantity = (string) ($options['quantity'] ?? '1');
    if (!is_numeric($quantity) || (float) $quantity <= 0) {
      throw new \InvalidArgumentException(dt('The quantity must be a positive number.'));
    }

    $result = $this->calculator->forPurchasable($entity, $store, $quantity, $at, NULL, PromiseContext::PURPOSE_SIMULATION);
    $this->logger()?->notice(dt('Policy: @policy. Store: @store (@zone).', [
      '@policy' => $result->policy?->id() ?? dt('none'),
      '@store' => $store->label(),
      '@zone' => $timezone->getName(),
    ]));
    if ($result->inputs !== NULL) {
      $parts = [];
      foreach ($result->inputs->toArray() as $key => $value) {
        $parts[] = $key . '=' . (is_bool($value) ? ($value ? 'yes' : 'no') : ($value ?? '-'));
      }
      $this->logger()?->notice(dt('Inputs: @inputs', ['@inputs' => implode(', ', $parts)]));
    }
    $timeline = $result->getTimeline();
    if ($timeline === NULL) {
      throw new \RuntimeException(dt('No promise can be made: @reason.', ['@reason' => (string) $result->getReason()]));
    }
    $rows = [];
    foreach ($timeline->getSegments() as $segment) {
      $rows[] = [
        'deadline' => $segment->deadline->setTimezone($timezone)->format('D Y-m-d H:i T'),
        'received' => $segment->receivedDate->format('D Y-m-d'),
        'ship' => $segment->shipDate->format('D Y-m-d'),
        'earliest' => $segment->deliveryEarliest?->format('D Y-m-d') ?? '',
        'latest' => $segment->deliveryLatest?->format('D Y-m-d') ?? '',
        'backordered' => $segment->backordered ? dt('yes') : dt('no'),
      ];
    }
    return new RowsOfFields($rows);
  }

  /**
   * Shows the promises stored on an order when it was placed.
   *
   * @param int|string $order
   *   The order ID.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'delivery-promise:order', aliases: ['dp-order'])]
  #[CLI\Argument(name: 'order', description: 'The order ID.')]
  #[CLI\FieldLabels(labels: [
    'scope' => 'Scope',
    'target' => 'ID',
    'ship' => 'Ship date',
    'earliest' => 'Arrives from',
    'latest' => 'Arrives by',
    'deadline' => 'Cutoff beaten',
    'backordered' => 'Backordered',
  ])]
  #[CLI\Usage(name: 'drush delivery-promise:order 42', description: 'What order 42 was promised, for the order, each shipment and each item.')]
  public function order(int|string $order, array $options = ['format' => 'table']): RowsOfFields {
    $entity = $this->entityTypeManager->getStorage('commerce_order')->load($order);
    if (!$entity instanceof OrderInterface) {
      throw new \InvalidArgumentException(dt('There is no order @order.', ['@order' => $order]));
    }
    $items = StoredPromises::all($entity);
    if ($items === []) {
      $this->logger()?->warning(dt('Order @order has no stored delivery promise.', ['@order' => $order]));
    }
    $timezone = $this->zoneOf($entity->getStore());
    $rows = [];
    foreach ($items as $item) {
      $rows[] = [
        'scope' => $item->getScope(),
        'target' => (string) ($item->getTargetId() ?? ''),
        'ship' => $item->getShipDate()?->toString() ?? '',
        'earliest' => $item->getDeliveryEarliest()?->toString() ?? '',
        'latest' => $item->getDeliveryLatest()?->toString() ?? '',
        'deadline' => $item->getDeadline()?->setTimezone($timezone)->format('Y-m-d H:i T') ?? '',
        'backordered' => $item->isBackordered() ? dt('yes') : dt('no'),
      ];
    }
    return new RowsOfFields($rows);
  }

  /**
   * Compares promised ship dates with when orders actually shipped.
   *
   * With Commerce Shipping each shipment's shipped time is compared with its
   * stored promise; otherwise an order's completed time with the order's.
   * Dates are compared in the store's time zone. Canceled orders and
   * shipments never ship, so they are left out. An order whose workflow
   * completes it when it is placed has no record of when it shipped.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'delivery-promise:audit', aliases: ['dp-audit'])]
  #[CLI\Option(name: 'from', description: 'The first placed date to include, YYYY-MM-DD; defaults to 30 days ago in the default store\'s time zone.')]
  #[CLI\Option(name: 'to', description: 'The last placed date to include, YYYY-MM-DD; defaults to today in the default store\'s time zone.')]
  #[CLI\Option(name: 'all', description: 'List every order, not only those shipped late or overdue.')]
  #[CLI\FieldLabels(labels: [
    'order' => 'Order',
    'scope' => 'Scope',
    'promised' => 'Promised ship date',
    'shipped' => 'Shipped',
    'outcome' => 'Outcome',
    // Calendar days: a Friday promise shipped on Monday is three days late.
    'days' => 'Calendar days late',
  ])]
  #[CLI\Usage(name: 'drush delivery-promise:audit --from=2026-11-01 --to=2026-11-30', description: 'Late and overdue shipments of November\'s orders, with totals.')]
  public function audit(array $options = ['from' => NULL, 'to' => NULL, 'all' => FALSE, 'format' => 'table']): RowsOfFields {
    // The default range is in the default store's days, as each order's
    // dates are in its store's, so that late evening is still today.
    $store_storage = $this->entityTypeManager->getStorage('commerce_store');
    assert($store_storage instanceof StoreStorageInterface);
    $store = $store_storage->loadDefault();
    $today = CalendarDate::fromDateTime($this->now(), $store !== NULL ? $this->calculator->storeTimezone($store) : new \DateTimeZone('UTC'));
    $from = $this->date($options['from'] ?? NULL) ?? $today->addDays(-30);
    $to = $this->date($options['to'] ?? NULL) ?? $today;
    $storage = $this->entityTypeManager->getStorage('commerce_order');
    $totals = array_fill_keys(['on_time', 'early', 'late', 'overdue', 'pending', 'unrecorded'], 0);
    $rows = [];
    $last_id = 0;
    do {
      // Chunked by ID so that any number of orders fits in memory.
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('order_id', $last_id, '>')
        ->condition('placed', $from->atMinutes(new \DateTimeZone('UTC'))->getTimestamp() - 86400, '>=')
        ->condition('placed', $to->atMinutes(new \DateTimeZone('UTC'), 1440)->getTimestamp() + 86400, '<')
        ->condition('state', ['draft', 'canceled'], 'NOT IN')
        ->sort('order_id')
        ->range(0, self::AUDIT_CHUNK)
        ->execute();
      foreach ($storage->loadMultiple($ids) as $order) {
        assert($order instanceof OrderInterface);
        $last_id = max($last_id, (int) $order->id());
        foreach ($this->auditOrder($order, $from, $to) as $row) {
          $totals[$row['key']]++;
          if (!empty($options['all']) || in_array($row['key'], ['late', 'overdue'], TRUE)) {
            unset($row['key']);
            $rows[] = $row;
          }
        }
      }
      $storage->resetCache($ids);
    } while (count($ids) === self::AUDIT_CHUNK);

    $counts = [
      '@from' => $from->toString(),
      '@to' => $to->toString(),
      '@on_time' => $totals['on_time'],
      '@early' => $totals['early'],
      '@late' => $totals['late'],
      '@overdue' => $totals['overdue'],
      '@pending' => $totals['pending'],
      '@unrecorded' => $totals['unrecorded'],
    ];
    $this->logger()?->notice($totals['unrecorded'] > 0
      ? dt('@from to @to: @on_time on time, @early early, @late late, @overdue overdue, @pending not due yet, @unrecorded without a shipping record.', $counts)
      : dt('@from to @to: @on_time on time, @early early, @late late, @overdue overdue, @pending not due yet.', $counts));
    if ($totals['unrecorded'] > 0) {
      $this->logger()?->warning(dt('@count cannot be audited: @its order workflow completes @it when @it is placed, so nothing records when @it shipped. Use a workflow with a fulfillment step, such as Commerce\'s "Fulfillment", or Commerce Shipping.', [
        '@count' => $totals['unrecorded'] === 1 ? dt('1 order') : dt('@n orders', ['@n' => $totals['unrecorded']]),
        '@its' => $totals['unrecorded'] === 1 ? dt('its') : dt('their'),
        '@it' => $totals['unrecorded'] === 1 ? dt('it') : dt('they'),
      ]));
    }
    return new RowsOfFields($rows);
  }

  /**
   * Audits one order.
   *
   * @return list<array<string, string>>
   *   One row per shipment, or one for the order, with an outcome key.
   */
  protected function auditOrder(OrderInterface $order, CalendarDate $from, CalendarDate $to): array {
    $timezone = $this->zoneOf($order->getStore());
    $placed = $order->getPlacedTime();
    if ($placed === NULL) {
      return [];
    }
    $placed_date = CalendarDate::fromDateTime(new \DateTimeImmutable('@' . $placed), $timezone);
    if ($placed_date->isBefore($from) || $placed_date->isAfter($to)) {
      return [];
    }
    $today = CalendarDate::fromDateTime($this->now(), $timezone);
    $rows = [];
    $shipments = $order->hasField('shipments') ? $order->get('shipments')->referencedEntities() : [];
    foreach ($shipments as $shipment) {
      if (is_object($shipment) && method_exists($shipment, 'getState') && $shipment->getState()->getId() === 'canceled') {
        continue;
      }
      $promise = StoredPromises::forShipment($order, (int) $shipment->id()) ?? StoredPromises::forOrder($order);
      if ($promise === NULL) {
        continue;
      }
      $shipped = is_object($shipment) && method_exists($shipment, 'getShippedTime') ? $shipment->getShippedTime() : NULL;
      $rows[] = $this->auditRow($order, DeliveryPromiseItem::SCOPE_SHIPMENT . ':' . $shipment->id(), $promise, $shipped, $timezone, $today);
    }
    if ($shipments === []) {
      $promise = StoredPromises::forOrder($order);
      if ($promise !== NULL && $this->completesAtPlacement($order)) {
        $rows[] = $this->unrecordedRow($order, $promise);
      }
      elseif ($promise !== NULL) {
        $completed = $order->getState()->getId() === 'completed' ? $order->getCompletedTime() : NULL;
        $rows[] = $this->auditRow($order, DeliveryPromiseItem::SCOPE_ORDER, $promise, $completed, $timezone, $today);
      }
    }
    return $rows;
  }

  /**
   * Whether placing an order takes it straight to completed.
   *
   * Commerce's Default workflow does, so the completed time is the placed
   * time and says nothing about when the order shipped.
   */
  protected function completesAtPlacement(OrderInterface $order): bool {
    $workflow = $order->getState()->getWorkflow();
    $place = $workflow ? $workflow->getTransition('place') : NULL;
    return $place !== NULL && $place->getToState()->getId() === 'completed';
  }

  /**
   * A row for a promise that nothing can be compared with.
   *
   * @return array<string, string>
   *   The row, with an outcome key.
   */
  protected function unrecordedRow(OrderInterface $order, DeliveryPromiseItem $promise): array {
    return [
      'order' => (string) ($order->getOrderNumber() ?? $order->id()),
      'scope' => DeliveryPromiseItem::SCOPE_ORDER,
      'promised' => $promise->getShipDate()?->toString() ?? '',
      'shipped' => '',
      'outcome' => dt('no shipping record'),
      'days' => '',
      'key' => 'unrecorded',
    ];
  }

  /**
   * Classifies one promise against when it shipped.
   *
   * @return array<string, string>
   *   The row, with an outcome key.
   */
  protected function auditRow(OrderInterface $order, string $scope, DeliveryPromiseItem $promise, ?int $shipped, \DateTimeZone $timezone, CalendarDate $today): array {
    $promised = $promise->getShipDate();
    $row = [
      'order' => (string) ($order->getOrderNumber() ?? $order->id()),
      'scope' => $scope,
      'promised' => $promised?->toString() ?? '',
      'shipped' => '',
      'outcome' => '',
      'days' => '',
      'key' => 'pending',
    ];
    if ($promised === NULL) {
      return $row;
    }
    if ($shipped === NULL) {
      $late = $promised->daysUntil($today);
      $row['key'] = $late > 0 ? 'overdue' : 'pending';
      $row['outcome'] = $late > 0 ? dt('overdue') : dt('not due yet');
      $row['days'] = $late > 0 ? (string) $late : '';
      return $row;
    }
    $date = CalendarDate::fromDateTime(new \DateTimeImmutable('@' . $shipped), $timezone);
    $late = $promised->daysUntil($date);
    $row['shipped'] = $date->toString();
    $row['key'] = $late > 0 ? 'late' : ($late < 0 ? 'early' : 'on_time');
    $row['outcome'] = match ($row['key']) {
      'late' => dt('late'),
      'early' => dt('early'),
      default => dt('on time'),
    };
    $row['days'] = $late > 0 ? (string) $late : '';
    return $row;
  }

  /**
   * Returns an order's store's time zone; UTC for an order without a store.
   */
  protected function zoneOf(?StoreInterface $store): \DateTimeZone {
    return $store !== NULL ? $this->calculator->storeTimezone($store) : new \DateTimeZone('UTC');
  }

  /**
   * Loads a variation by ID or SKU.
   */
  protected function loadVariation(string $id_or_sku): PurchasableEntityInterface {
    $storage = $this->entityTypeManager->getStorage('commerce_product_variation');
    $entity = ctype_digit($id_or_sku) ? $storage->load($id_or_sku) : NULL;
    if ($entity === NULL) {
      $found = $storage->loadByProperties(['sku' => $id_or_sku]);
      $entity = $found !== [] ? reset($found) : NULL;
    }
    if (!$entity instanceof PurchasableEntityInterface) {
      throw new \InvalidArgumentException(dt('There is no product variation with the ID or SKU @id.', ['@id' => $id_or_sku]));
    }
    return $entity;
  }

  /**
   * Picks the store: the option, the product's only store, or the default.
   */
  protected function store(PurchasableEntityInterface $entity, mixed $id): StoreInterface {
    $storage = $this->entityTypeManager->getStorage('commerce_store');
    if ($id !== NULL && $id !== '') {
      $store = $storage->load($id);
      if (!$store instanceof StoreInterface) {
        throw new \InvalidArgumentException(dt('There is no store @id.', ['@id' => (string) $id]));
      }
      return $store;
    }
    $stores = array_values($entity->getStores());
    if (count($stores) === 1) {
      return $stores[0];
    }
    $default = method_exists($storage, 'loadDefault') ? $storage->loadDefault() : NULL;
    if ($default instanceof StoreInterface) {
      return $default;
    }
    throw new \InvalidArgumentException(dt('Name a store with --store.'));
  }

  /**
   * Parses --at in a time zone.
   */
  protected function instant(mixed $value, \DateTimeZone $timezone): \DateTimeImmutable {
    if ($value === NULL || $value === '') {
      return $this->now();
    }
    $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', (string) $value, $timezone);
    if ($at === FALSE || $at->format('Y-m-d H:i') !== $value) {
      throw new \InvalidArgumentException(dt('Give --at as YYYY-MM-DD HH:MM, such as "2026-12-24 13:30".'));
    }
    return $at;
  }

  /**
   * Returns now.
   */
  protected function now(): \DateTimeImmutable {
    return new \DateTimeImmutable('@' . $this->time->getCurrentTime());
  }

  /**
   * Parses a YYYY-MM-DD option.
   */
  protected function date(mixed $value): ?CalendarDate {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    try {
      return CalendarDate::fromString((string) $value);
    }
    catch (\InvalidArgumentException) {
      throw new \InvalidArgumentException(dt('Give dates as YYYY-MM-DD.'));
    }
  }

}
