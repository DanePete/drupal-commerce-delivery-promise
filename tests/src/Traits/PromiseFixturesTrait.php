<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Traits;

use Drupal\business_calendar\BusinessCalendarInterface;
use Drupal\business_calendar\Model\HolidayRule;
use Drupal\business_calendar\Model\TimeRange;
use Drupal\commerce_delivery_promise\Entity\PromisePolicy;
use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\commerce_delivery_promise\Plugin\Commerce\EntityTrait\LeadTime;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\commerce_product\Entity\ProductVariationTypeInterface;
use Drupal\commerce_store\Entity\Store;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Config\DatabaseStorage;
use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
use Drupal\Core\Url;
use Drupal\user\Entity\Role;

/**
 * Made-up stores, calendars, policies and products for the tests.
 *
 * Calendars come from Business Calendar's presets through its public API, so
 * the tests do not depend on how holiday rules are stored.
 */
trait PromiseFixturesTrait {

  /**
   * Creates a store in a time zone.
   */
  protected function createStoreIn(string $timezone, string $name = 'Acme Outfitters', bool $default = TRUE): StoreInterface {
    $store = Store::create([
      'type' => 'online',
      'uid' => 1,
      'name' => $name,
      'mail' => 'orders@example.test',
      'default_currency' => 'USD',
      'timezone' => $timezone,
      'address' => [
        'country_code' => 'US',
        'address_line1' => '1 Example Way',
        'locality' => 'Springfield',
        'administrative_area' => 'WI',
        'postal_code' => '53597',
      ],
      'billing_countries' => ['US'],
      'is_default' => $default,
    ]);
    $store->save();
    return $store;
  }

  /**
   * Grants permissions to a role.
   *
   * The Role entity's own method, because user_role_grant_permissions() is
   * deprecated from Drupal 11.5.
   *
   * @param string $role_id
   *   The role's ID.
   * @param list<string> $permissions
   *   The permissions.
   */
  protected function grantRolePermissions(string $role_id, array $permissions): void {
    $role = Role::load($role_id);
    $this->assertNotNull($role, "The $role_id role exists.");
    foreach ($permissions as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();
  }

  /**
   * Creates a calendar from a preset, open 09:00-17:00 on weekdays.
   *
   * @param string $id
   *   The machine name.
   * @param string $timezone
   *   The time zone.
   * @param string $preset
   *   A Business Calendar preset: us_federal, uk_england_wales or
   *   canada_federal.
   * @param array<int, string> $hours
   *   Opening hours by ISO weekday, such as [6 => '09:00-12:00'], replacing
   *   the preset's.
   */
  protected function createCalendar(string $id, string $timezone, string $preset = 'us_federal', array $hours = []): BusinessCalendarInterface {
    $calendar = \Drupal::service('business_calendar.preset_repository')->createCalendar($preset, $id, [
      'label' => 'Acme ' . $id,
      'timezone' => $timezone,
    ]);
    foreach ($hours as $weekday => $ranges) {
      $calendar->setHours($weekday, TimeRange::parseList($ranges));
    }
    $calendar->save();
    return $calendar;
  }

  /**
   * Adds a one-off closure or special-hours day to a calendar.
   *
   * @param \Drupal\business_calendar\BusinessCalendarInterface $calendar
   *   The calendar.
   * @param string $date
   *   The date, YYYY-MM-DD.
   * @param string $hours
   *   Special hours such as "09:00-12:00", or empty to close the day.
   */
  protected function addDay(BusinessCalendarInterface $calendar, string $date, string $hours = ''): void {
    $values = [
      'id' => 'day_' . str_replace('-', '_', $date),
      'label' => 'Stocktake ' . $date,
      'type' => 'date',
      'date' => $date,
      'observance' => 'none',
    ];
    if ($hours !== '') {
      $values['hours'] = TimeRange::splitText($hours);
    }
    $calendar->setRule(HolidayRule::fromArray($values))->save();
  }

  /**
   * Creates a policy.
   *
   * @param array<string, mixed> $values
   *   Values replacing the defaults: every store, calendar "acme", cutoff
   *   14:00, no handling, transit 2-4 days.
   */
  protected function createPolicy(array $values = []): PromisePolicyInterface {
    $policy = PromisePolicy::create($values + [
      'id' => 'acme',
      'label' => 'Acme warehouse',
      'calendar' => 'acme',
      'cutoff' => '14:00',
      'clamp_to_closing' => TRUE,
      'handling_days' => 0,
      'backorder_days' => NULL,
      'transit' => ['calendar' => NULL, 'min' => 2, 'max' => 4],
      'shipping_methods' => [],
      'display' => PromisePolicy::DEFAULT_DISPLAY,
    ]);
    $policy->save();
    return $policy;
  }

  /**
   * Creates a product with one variation in a store.
   *
   * @param string $sku
   *   The SKU.
   * @param list<\Drupal\commerce_store\Entity\StoreInterface> $stores
   *   The stores.
   * @param array<string, mixed> $values
   *   More variation values, such as lead time fields.
   * @param string $type
   *   The variation type.
   */
  protected function createVariation(string $sku, array $stores, array $values = [], string $type = 'default'): ProductVariationInterface {
    $variation = ProductVariation::create($values + [
      'type' => $type,
      'sku' => $sku,
      'title' => 'Acme ' . $sku,
      'status' => 1,
      'price' => ['number' => '12.00', 'currency_code' => 'USD'],
    ]);
    $variation->save();
    Product::create([
      'type' => 'default',
      'title' => 'Acme ' . $sku,
      'stores' => $stores,
      'variations' => [$variation],
    ])->save();
    $variation = ProductVariation::load($variation->id());
    assert($variation instanceof ProductVariationInterface);
    return $variation;
  }

  /**
   * Creates a draft order (a cart) with items.
   *
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   * @param list<array{0: \Drupal\commerce_product\Entity\ProductVariationInterface, 1: string}> $lines
   *   Variations and quantities.
   */
  protected function createCart(StoreInterface $store, array $lines): OrderInterface {
    $items = [];
    foreach ($lines as [$variation, $quantity]) {
      $item = OrderItem::create([
        'type' => 'default',
        'purchased_entity' => $variation,
        'quantity' => $quantity,
        'unit_price' => $variation->getPrice(),
      ]);
      $item->save();
      $items[] = $item;
    }
    $order = Order::create([
      'type' => 'default',
      'store_id' => $store,
      'mail' => 'customer@example.test',
      'order_items' => $items,
      'state' => 'draft',
    ]);
    $order->save();
    return $order;
  }

  /**
   * Loads a policy fresh from storage, failing the test if it is missing.
   *
   * A browser test saves through another process, and this process's config
   * cache can stay stale: with APCu on the command line, the fast cache checks
   * for newer writes only once per process. So the record is checked in the
   * database, and this process's cached copies are dropped before loading.
   */
  protected function loadPolicy(string $id = 'acme'): PromisePolicyInterface {
    $this->assertIsArray($this->policyRecord($id), "Policy $id exists.");
    $name = $this->policyConfigName($id);
    \Drupal::service('cache.config')->delete($name);
    \Drupal::configFactory()->reset($name);
    $storage = \Drupal::entityTypeManager()->getStorage('commerce_delivery_promise_policy');
    $storage->resetCache([$id]);
    $policy = $storage->load($id);
    $this->assertInstanceOf(PromisePolicyInterface::class, $policy);
    return $policy;
  }

  /**
   * Returns a policy's configuration name.
   */
  protected function policyConfigName(string $id): string {
    $type = \Drupal::entityTypeManager()->getDefinition('commerce_delivery_promise_policy');
    $this->assertInstanceOf(ConfigEntityTypeInterface::class, $type);
    return $type->getConfigPrefix() . '.' . $id;
  }

  /**
   * Reads a policy's stored configuration past every cache.
   *
   * @return array<string, mixed>|false
   *   The stored configuration, or FALSE when there is none.
   */
  protected function policyRecord(string $id): array|false {
    return (new DatabaseStorage(\Drupal::database(), 'config'))->read($this->policyConfigName($id));
  }

  /**
   * Loads a business calendar, failing the test if it is missing.
   */
  protected function loadCalendar(string $id = 'acme'): BusinessCalendarInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('business_calendar');
    $storage->resetCache([$id]);
    $calendar = $storage->load($id);
    assert($calendar instanceof BusinessCalendarInterface, "Calendar $id exists.");
    return $calendar;
  }

  /**
   * Returns whether a policy exists, read fresh from storage.
   */
  protected function policyExists(string $id = 'acme'): bool {
    return $this->policyRecord($id) !== FALSE;
  }

  /**
   * Loads the default product variation type.
   */
  protected function loadVariationType(string $id = 'default'): ProductVariationTypeInterface {
    $type = ProductVariationType::load($id);
    assert($type instanceof ProductVariationTypeInterface);
    return $type;
  }

  /**
   * Gives the default variation type the lead time trait and its fields.
   */
  protected function installLeadTimeTrait(): void {
    $type = $this->loadVariationType();
    $type->setTraits([LeadTime::ID]);
    $type->save();
    $trait = new LeadTime([], LeadTime::ID, [
      'id' => LeadTime::ID,
      'provider' => 'commerce_delivery_promise',
    ]);
    \Drupal::service('plugin.manager.commerce_entity_trait')->installTrait($trait, 'commerce_product_variation', 'default');
  }

  /**
   * Returns the URL of a variation's product.
   */
  protected function productUrl(ProductVariationInterface $variation): Url {
    $product = $variation->getProduct();
    assert($product !== NULL);
    return $product->toUrl();
  }

  /**
   * Returns an instant from a wall-clock time in a time zone.
   */
  protected function at(string $time, string $timezone = 'America/Chicago'): \DateTimeImmutable {
    return new \DateTimeImmutable($time, new \DateTimeZone($timezone));
  }

}
