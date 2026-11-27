<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Entity;

use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_delivery_promise\Form\PromisePolicyForm;
use Drupal\commerce_delivery_promise\Model\PromiseInputs;
use Drupal\commerce_delivery_promise\PromisePolicyListBuilder;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the delivery promise policy configuration entity.
 */
#[ConfigEntityType(
  id: 'commerce_delivery_promise_policy',
  label: new TranslatableMarkup('Delivery promise policy'),
  label_collection: new TranslatableMarkup('Delivery promises'),
  label_singular: new TranslatableMarkup('delivery promise policy'),
  label_plural: new TranslatableMarkup('delivery promise policies'),
  config_prefix: 'policy',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'status' => 'status',
    'weight' => 'weight',
  ],
  handlers: [
    'list_builder' => PromisePolicyListBuilder::class,
    'form' => [
      'add' => PromisePolicyForm::class,
      'edit' => PromisePolicyForm::class,
      'delete' => EntityDeleteForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/commerce/config/store/delivery-promises',
    'add-form' => '/admin/commerce/config/store/delivery-promises/add',
    'edit-form' => '/admin/commerce/config/store/delivery-promises/{commerce_delivery_promise_policy}',
    'delete-form' => '/admin/commerce/config/store/delivery-promises/{commerce_delivery_promise_policy}/delete',
  ],
  admin_permission: 'administer commerce delivery promise',
  label_count: [
    'singular' => '@count delivery promise policy',
    'plural' => '@count delivery promise policies',
  ],
  config_export: [
    'id',
    'label',
    'status',
    'weight',
    'stores',
    'variation_types',
    'calendar',
    'cutoff',
    'clamp_to_closing',
    'handling_days',
    'backorder_days',
    'transit',
    'shipping_methods',
    'display',
  ],
)]
class PromisePolicy extends ConfigEntityBase implements PromisePolicyInterface {

  /**
   * The display settings a new policy starts with.
   */
  public const DEFAULT_DISPLAY = [
    'countdown_hours' => 12,
    'horizon_days' => 14,
    'date_format' => 'D j M',
    'time_format' => 'H:i T',
    'stored_date_format' => 'D j M Y',
    'rate_estimates' => TRUE,
  ];

  /**
   * The machine name.
   */
  protected ?string $id = NULL;

  /**
   * The administrative name.
   */
  protected ?string $label = NULL;

  /**
   * The weight; the first applicable policy by weight wins.
   *
   * Scalar properties are nullable so that a hand-edited configuration
   * file with an empty value loads, fails validation and shows on the
   * status report, instead of breaking every page with a type error.
   */
  protected ?int $weight = 0;

  /**
   * UUIDs of the stores the policy applies to; empty for every store.
   *
   * @var list<string>
   */
  protected ?array $stores = [];

  /**
   * Product variation types that get promises; empty for every type.
   *
   * @var list<string>
   */
  protected ?array $variation_types = [];

  /**
   * The business calendar's machine name.
   */
  protected ?string $calendar = NULL;

  /**
   * The order cutoff, "HH:MM" in the store's time zone.
   */
  protected ?string $cutoff = '14:00';

  /**
   * Whether the cutoff moves to an earlier closing time.
   */
  protected ?bool $clamp_to_closing = TRUE;

  /**
   * Business days between receiving and shipping an order.
   */
  protected ?int $handling_days = 0;

  /**
   * Default business days a backordered item adds, or NULL for none.
   */
  protected ?int $backorder_days = NULL;

  /**
   * The default transit time.
   *
   * @var array{calendar: string|null, min: int|null, max: int|null}
   */
  protected ?array $transit = [
    'calendar' => NULL,
    'min' => NULL,
    'max' => NULL,
  ];

  /**
   * Transit times of individual shipping methods.
   *
   * @var list<array{shipping_method: string, calendar: string|null, min: int, max: int}>
   */
  protected ?array $shipping_methods = [];

  /**
   * Display settings.
   *
   * @var array{countdown_hours: int, horizon_days: int, date_format: string, time_format: string, stored_date_format: string, rate_estimates: bool}
   */
  protected ?array $display = self::DEFAULT_DISPLAY;

  /**
   * {@inheritdoc}
   */
  public function getWeight(): int {
    return (int) $this->weight;
  }

  /**
   * {@inheritdoc}
   */
  public function setWeight(int $weight): static {
    $this->weight = $weight;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getStoreUuids(): array {
    return array_values($this->stores ?? []);
  }

  /**
   * {@inheritdoc}
   */
  public function setStoreUuids(array $uuids): static {
    $this->stores = array_values(array_unique(array_filter($uuids)));
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function appliesToStore(StoreInterface $store): bool {
    $stores = $this->getStoreUuids();
    return $stores === [] || in_array($store->uuid(), $stores, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getVariationTypes(): array {
    return array_values($this->variation_types ?? []);
  }

  /**
   * {@inheritdoc}
   */
  public function appliesToPurchasable(PurchasableEntityInterface $entity): bool {
    $types = $this->getVariationTypes();
    if ($types === [] || !$entity instanceof ProductVariationInterface) {
      return TRUE;
    }
    return in_array($entity->bundle(), $types, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getCalendarId(): string {
    return (string) $this->calendar;
  }

  /**
   * {@inheritdoc}
   */
  public function getCutoff(): string {
    return (string) $this->cutoff;
  }

  /**
   * {@inheritdoc}
   */
  public function isClampedToClosing(): bool {
    return (bool) $this->clamp_to_closing;
  }

  /**
   * {@inheritdoc}
   */
  public function getHandlingDays(): int {
    return (int) $this->handling_days;
  }

  /**
   * {@inheritdoc}
   */
  public function getBackorderDays(): ?int {
    return $this->backorder_days;
  }

  /**
   * {@inheritdoc}
   */
  public function getTransit(): array {
    return [
      'calendar' => isset($this->transit['calendar']) && $this->transit['calendar'] !== '' ? (string) $this->transit['calendar'] : NULL,
      'min' => isset($this->transit['min']) ? (int) $this->transit['min'] : NULL,
      'max' => isset($this->transit['max']) ? (int) $this->transit['max'] : NULL,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getShippingMethodTransit(string $uuid): ?array {
    foreach ($this->getShippingMethodTransits() as $row) {
      if ($row['shipping_method'] === $uuid) {
        return $row;
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getShippingMethodTransits(): array {
    $rows = [];
    foreach ($this->shipping_methods ?? [] as $row) {
      $rows[] = [
        'shipping_method' => (string) $row['shipping_method'],
        'calendar' => isset($row['calendar']) && $row['calendar'] !== '' ? (string) $row['calendar'] : NULL,
        'min' => (int) $row['min'],
        'max' => (int) $row['max'],
      ];
    }
    return $rows;
  }

  /**
   * {@inheritdoc}
   */
  public function getDisplaySetting(string $key): mixed {
    if (!array_key_exists($key, self::DEFAULT_DISPLAY)) {
      throw new \InvalidArgumentException(sprintf('There is no display setting "%s".', $key));
    }
    return $this->display[$key] ?? self::DEFAULT_DISPLAY[$key];
  }

  /**
   * {@inheritdoc}
   */
  public function createInputs(\DateTimeZone $timezone, ?string $shipping_method_uuid = NULL): PromiseInputs {
    $transit = $this->getTransit();
    if ($shipping_method_uuid !== NULL && ($row = $this->getShippingMethodTransit($shipping_method_uuid)) !== NULL) {
      // A method's own transit replaces the default, and its calendar
      // replaces the default transit calendar only when it names one.
      $transit = [
        'calendar' => $row['calendar'] ?? $transit['calendar'],
        'min' => $row['min'],
        'max' => $row['max'],
      ];
    }
    return new PromiseInputs(
      calendarId: $this->getCalendarId(),
      timezone: $timezone,
      cutoffMinutes: PromiseInputs::parseTime($this->getCutoff()),
      clampToClosing: $this->isClampedToClosing(),
      handlingDays: $this->getHandlingDays(),
      backorderDays: $this->backorder_days,
      transitCalendarId: $transit['calendar'],
      transitMin: $transit['min'],
      transitMax: $transit['max'],
    );
  }

  /**
   * {@inheritdoc}
   */
  public function calculateDependencies() {
    parent::calculateDependencies();
    $storage = $this->entityTypeManager()->getStorage('business_calendar');
    $calendars = array_filter(array_merge(
      [$this->calendar, $this->getTransit()['calendar']],
      array_column($this->getShippingMethodTransits(), 'calendar'),
    ));
    foreach ($storage->loadMultiple(array_unique($calendars)) as $calendar) {
      $this->addDependency('config', $calendar->getConfigDependencyName());
    }
    if ($this->getVariationTypes() !== []) {
      $types = $this->entityTypeManager()->getStorage('commerce_product_variation_type')->loadMultiple($this->getVariationTypes());
      foreach ($types as $type) {
        $this->addDependency('config', $type->getConfigDependencyName());
      }
    }
    return $this;
  }

  /**
   * {@inheritdoc}
   *
   * Losing an optional calendar or a variation type only narrows the policy;
   * losing the business calendar leaves nothing to promise from, so the
   * policy is deleted with it, which the calendar's delete form lists.
   *
   * @param array<string, array<int|string, mixed>> $dependencies
   *   The dependencies being removed, by type.
   */
  public function onDependencyRemoval(array $dependencies) {
    $changed = parent::onDependencyRemoval($dependencies);
    $removed = [];
    foreach ($dependencies['config'] ?? [] as $dependency) {
      if (is_object($dependency) && method_exists($dependency, 'getEntityTypeId') && method_exists($dependency, 'id')) {
        $removed[$dependency->getEntityTypeId()][] = (string) $dependency->id();
      }
    }
    $calendars = $removed['business_calendar'] ?? [];
    if (in_array($this->calendar, $calendars, TRUE)) {
      return $changed;
    }
    if ($calendars !== []) {
      if (in_array($this->transit['calendar'] ?? NULL, $calendars, TRUE)) {
        $this->transit['calendar'] = NULL;
        $changed = TRUE;
      }
      $rows = $this->getShippingMethodTransits();
      foreach ($rows as $delta => $row) {
        if (in_array($row['calendar'], $calendars, TRUE)) {
          $rows[$delta]['calendar'] = NULL;
          $changed = TRUE;
        }
      }
      $this->shipping_methods = $rows;
    }
    $types = $removed['commerce_product_variation_type'] ?? [];
    if ($types !== [] && array_intersect($this->getVariationTypes(), $types) !== []) {
      $remaining = array_values(array_diff($this->getVariationTypes(), $types));
      if ($remaining === []) {
        // Every type it was limited to is gone; widening it to all types
        // would start promising products nobody chose, so switch it off.
        $this->setStatus(FALSE);
      }
      $this->variation_types = $remaining;
      $changed = TRUE;
    }
    return $changed;
  }

}
