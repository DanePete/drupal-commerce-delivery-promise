<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Entity;

use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_delivery_promise\Model\PromiseInputs;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * A delivery promise policy: how one or more stores promise delivery.
 *
 * Policies are configuration. The first enabled policy, in weight order,
 * that applies to an order's store decides its promises; a policy with no
 * stores applies to every store, so a single-store site needs one policy.
 * Stores and shipping methods are content, so a policy refers to them by
 * UUID and deploys to every environment that shares those UUIDs.
 */
interface PromisePolicyInterface extends ConfigEntityInterface {

  /**
   * The longest handling, backorder or transit time configuration takes.
   */
  public const MAX_CONFIGURED_DAYS = 365;

  /**
   * The longest horizon, in calendar days, a page may carry.
   */
  public const MAX_HORIZON_DAYS = 60;

  /**
   * Returns the weight; lower weights are tried first.
   */
  public function getWeight(): int;

  /**
   * Sets the weight.
   *
   * @return $this
   */
  public function setWeight(int $weight): static;

  /**
   * Returns the UUIDs of the stores the policy applies to.
   *
   * @return list<string>
   *   The UUIDs; empty when the policy applies to every store.
   */
  public function getStoreUuids(): array;

  /**
   * Sets the stores the policy applies to.
   *
   * @param list<string> $uuids
   *   Store UUIDs; empty for every store.
   *
   * @return $this
   */
  public function setStoreUuids(array $uuids): static;

  /**
   * Returns whether the policy applies to a store.
   */
  public function appliesToStore(StoreInterface $store): bool;

  /**
   * Returns the product variation types that get promises.
   *
   * @return list<string>
   *   Bundle machine names; empty when every type does.
   */
  public function getVariationTypes(): array;

  /**
   * Returns whether a purchasable entity gets a promise under this policy.
   *
   * Purchasable entities that are not product variations always do.
   */
  public function appliesToPurchasable(PurchasableEntityInterface $entity): bool;

  /**
   * Returns the business calendar's machine name.
   */
  public function getCalendarId(): string;

  /**
   * Returns the order cutoff as "HH:MM" in the store's time zone.
   */
  public function getCutoff(): string;

  /**
   * Returns whether the cutoff moves to an earlier closing time.
   */
  public function isClampedToClosing(): bool;

  /**
   * Returns the handling time in business days.
   */
  public function getHandlingDays(): int;

  /**
   * Returns the default backorder lead time, or NULL when there is none.
   */
  public function getBackorderDays(): ?int;

  /**
   * Returns the default transit time and calendar.
   *
   * @return array{calendar: string|null, min: int|null, max: int|null}
   *   The calendar (NULL for the business calendar) and the fewest and most
   *   business days in transit (NULL when no delivery window is promised).
   */
  public function getTransit(): array;

  /**
   * Returns the transit time configured for a shipping method.
   *
   * @param string $uuid
   *   The shipping method's UUID.
   *
   * @return array{shipping_method: string, calendar: string|null, min: int, max: int}|null
   *   The method's transit, or NULL when it uses the default.
   */
  public function getShippingMethodTransit(string $uuid): ?array;

  /**
   * Returns every shipping method's transit time.
   *
   * @return list<array{shipping_method: string, calendar: string|null, min: int, max: int}>
   *   The rows, in order.
   */
  public function getShippingMethodTransits(): array;

  /**
   * Returns a display setting.
   *
   * @param string $key
   *   One of countdown_hours, horizon_days, date_format, time_format,
   *   stored_date_format, rate_estimates.
   */
  public function getDisplaySetting(string $key): mixed;

  /**
   * Creates the starting inputs of a line under this policy.
   *
   * @param \DateTimeZone $timezone
   *   The store's time zone.
   * @param string|null $shipping_method_uuid
   *   The shipping method the line ships with, if known.
   */
  public function createInputs(\DateTimeZone $timezone, ?string $shipping_method_uuid = NULL): PromiseInputs;

}
