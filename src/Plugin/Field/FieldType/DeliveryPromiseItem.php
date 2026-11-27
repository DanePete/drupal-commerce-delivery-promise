<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Plugin\Field\FieldType;

use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce_delivery_promise\Model\PromiseSegment;
use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\Core\TypedData\MapDataDefinition;

/**
 * Stores a promise made when an order was placed.
 *
 * The order's "delivery_promise" base field holds one item per scope: the
 * whole order, each shipment and each order item, so that what a customer
 * was told can be shown, emailed and audited later without recalculating
 * anything. Dates are stored as "YYYY-MM-DD" so that Views can sort and
 * filter on them; the deadline is the cutoff the order beat; "data" keeps the
 * inputs (policy, calendars, cutoff, lead and transit days) for audits.
 *
 * @property string $scope
 * @property int|null $target_id
 * @property string $ship_date
 * @property string|null $delivery_earliest
 * @property string|null $delivery_latest
 * @property int|null $deadline
 * @property bool $backordered
 * @property array<string, mixed> $data
 */
#[FieldType(
  id: 'commerce_delivery_promise',
  label: new TranslatableMarkup('Delivery promise'),
  description: new TranslatableMarkup('The ship date and delivery window promised when an order was placed.'),
  category: 'commerce',
  default_formatter: 'commerce_delivery_promise_stored',
  no_ui: TRUE,
)]
class DeliveryPromiseItem extends FieldItemBase {

  /**
   * The scope of the promise for the whole order.
   */
  public const SCOPE_ORDER = 'order';

  /**
   * The scope of a shipment's promise; target_id is the shipment ID.
   */
  public const SCOPE_SHIPMENT = 'shipment';

  /**
   * The scope of an order item's promise; target_id is the order item ID.
   */
  public const SCOPE_ORDER_ITEM = 'order_item';

  /**
   * {@inheritdoc}
   *
   * @return array<string, \Drupal\Core\TypedData\DataDefinitionInterface>
   *   The properties.
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    $date = '/^\d{4}-\d{2}-\d{2}$/';
    $properties = [];
    $properties['scope'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Scope'))
      ->setRequired(TRUE)
      ->addConstraint('AllowedValues', ['choices' => [self::SCOPE_ORDER, self::SCOPE_SHIPMENT, self::SCOPE_ORDER_ITEM]]);
    $properties['target_id'] = DataDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Shipment or order item ID'));
    $properties['ship_date'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Ship date'))
      ->setRequired(TRUE)
      ->addConstraint('Regex', ['pattern' => $date]);
    $properties['delivery_earliest'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Earliest delivery date'))
      ->addConstraint('Regex', ['pattern' => $date]);
    $properties['delivery_latest'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Latest delivery date'))
      ->addConstraint('Regex', ['pattern' => $date]);
    $properties['deadline'] = DataDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Cutoff the order beat'));
    $properties['backordered'] = DataDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Backordered'));
    $properties['data'] = MapDataDefinition::create()
      ->setLabel(new TranslatableMarkup('Inputs'));
    return $properties;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The schema.
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'scope' => [
          'type' => 'varchar_ascii',
          'length' => 16,
          'not null' => TRUE,
          'default' => self::SCOPE_ORDER,
        ],
        'target_id' => [
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => FALSE,
        ],
        'ship_date' => [
          'type' => 'varchar_ascii',
          'length' => 10,
          'not null' => TRUE,
          'default' => '',
        ],
        'delivery_earliest' => [
          'type' => 'varchar_ascii',
          'length' => 10,
          'not null' => FALSE,
        ],
        'delivery_latest' => [
          'type' => 'varchar_ascii',
          'length' => 10,
          'not null' => FALSE,
        ],
        'deadline' => [
          'type' => 'int',
          'size' => 'big',
          'not null' => FALSE,
        ],
        'backordered' => [
          'type' => 'int',
          'size' => 'tiny',
          'not null' => TRUE,
          'default' => 0,
        ],
        'data' => [
          'type' => 'blob',
          'size' => 'big',
          'serialize' => TRUE,
        ],
      ],
      'indexes' => [
        'ship_date' => ['ship_date'],
        'scope_target' => ['scope', 'target_id'],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function mainPropertyName(): string {
    return 'ship_date';
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty(): bool {
    $value = $this->get('ship_date')->getValue();
    return $value === NULL || $value === '';
  }

  /**
   * Builds the values of an item from a segment.
   *
   * @param string $scope
   *   One of the SCOPE_* constants.
   * @param int|null $target_id
   *   The shipment or order item ID; NULL for the order.
   * @param \Drupal\commerce_delivery_promise\Model\PromiseSegment $segment
   *   The promise the order got.
   * @param array<string, mixed> $data
   *   The inputs, for audits.
   *
   * @return array<string, mixed>
   *   The values.
   */
  public static function valuesFromSegment(string $scope, ?int $target_id, PromiseSegment $segment, array $data = []): array {
    return [
      'scope' => $scope,
      'target_id' => $target_id,
      'ship_date' => $segment->shipDate->toString(),
      'delivery_earliest' => $segment->deliveryEarliest?->toString(),
      'delivery_latest' => $segment->deliveryLatest?->toString(),
      'deadline' => $segment->deadline->getTimestamp(),
      'backordered' => $segment->backordered,
      'data' => $data,
    ];
  }

  /**
   * Returns the scope.
   */
  public function getScope(): string {
    return (string) $this->get('scope')->getValue();
  }

  /**
   * Returns the shipment or order item ID, or NULL for the order.
   */
  public function getTargetId(): ?int {
    $value = $this->get('target_id')->getValue();
    return $value === NULL || $value === '' ? NULL : (int) $value;
  }

  /**
   * Returns the promised ship date.
   */
  public function getShipDate(): ?CalendarDate {
    return self::date($this->get('ship_date')->getValue());
  }

  /**
   * Returns the earliest promised delivery date, or NULL.
   */
  public function getDeliveryEarliest(): ?CalendarDate {
    return self::date($this->get('delivery_earliest')->getValue());
  }

  /**
   * Returns the latest promised delivery date, or NULL.
   */
  public function getDeliveryLatest(): ?CalendarDate {
    return self::date($this->get('delivery_latest')->getValue());
  }

  /**
   * Returns the cutoff the order beat, or NULL.
   */
  public function getDeadline(): ?\DateTimeImmutable {
    $value = $this->get('deadline')->getValue();
    return is_numeric($value) ? new \DateTimeImmutable('@' . (int) $value) : NULL;
  }

  /**
   * Returns whether a backordered item decided the promise.
   */
  public function isBackordered(): bool {
    return (bool) $this->get('backordered')->getValue();
  }

  /**
   * Returns the stored inputs.
   *
   * @return array<string, mixed>
   *   The inputs, as the calculator recorded them.
   */
  public function getData(): array {
    $value = $this->get('data')->getValue();
    return is_array($value) ? $value : [];
  }

  /**
   * Parses a stored date, tolerating a malformed one.
   */
  private static function date(mixed $value): ?CalendarDate {
    if (!is_string($value) || $value === '') {
      return NULL;
    }
    try {
      return CalendarDate::fromString($value);
    }
    catch (\InvalidArgumentException) {
      return NULL;
    }
  }

}
