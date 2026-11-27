<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Hook;

use Drupal\business_calendar\BusinessCalendarCalculatorInterface;
use Drupal\business_calendar\BusinessCalendarInterface;
use Drupal\business_calendar\Exception\BusinessCalendarException;
use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Link;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Status report entries for delivery promises.
 *
 * Flags the misconfigurations that silently stop promises from showing: no
 * enabled policy, a store no policy covers, a policy that fails validation
 * (only configuration written outside the form can), an unusable calendar,
 * and transit times for shipping methods that no longer exist.
 */
class RequirementsHooks {

  use StringTranslationTrait;

  /**
   * The most stores checked for a policy, to keep the report fast.
   */
  protected const MAX_STORES = 200;

  /**
   * Constructs the requirements check.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads policies, stores and shipping methods.
   * @param \Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface $calculator
   *   Resolves each store's policy.
   * @param \Drupal\business_calendar\BusinessCalendarCalculatorInterface $calendarCalculator
   *   Checks that each calendar can be used.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Supplies today.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected DeliveryPromiseCalculatorInterface $calculator,
    protected BusinessCalendarCalculatorInterface $calendarCalculator,
    protected TimeInterface $time,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $policies = array_filter(
      $this->entityTypeManager->getStorage('commerce_delivery_promise_policy')->loadMultiple(),
      static fn ($policy): bool => $policy instanceof PromisePolicyInterface,
    );
    $enabled = array_filter($policies, static fn (PromisePolicyInterface $policy): bool => (bool) $policy->status());
    $errors = [];
    $warnings = [];

    if ($enabled === []) {
      $warnings[] = $this->t('No delivery promise policy is enabled, so no ship dates or delivery windows are shown. <a href=":url">Add a policy</a>.', [
        ':url' => Url::fromRoute('entity.commerce_delivery_promise_policy.add_form')->toString(),
      ]);
    }
    foreach ($enabled as $policy) {
      $link = Link::fromTextAndUrl((string) ($policy->label() ?? $policy->id()), $policy->toUrl('edit-form'))->toString();
      foreach ($policy->getTypedData()->validate() as $violation) {
        $errors[] = $this->t('@policy: @path: @message', [
          '@policy' => $link,
          '@path' => $violation->getPropertyPath(),
          '@message' => $violation->getMessage(),
        ]);
      }
      $this->checkCalendars($policy, $link, $errors);
      $this->checkTimeZones($policy, $link, $warnings);
      $this->checkShippingMethods($policy, $link, $warnings);
    }
    if ($enabled !== []) {
      $uncovered = $this->storesWithoutPolicy();
      if ($uncovered !== []) {
        $warnings[] = $this->formatPlural(count($uncovered), 'No enabled policy applies to the store @stores, so it shows no promises.', 'No enabled policy applies to these stores, so they show no promises: @stores.', [
          '@stores' => implode(', ', $uncovered),
        ]);
      }
    }

    $requirement = [
      'title' => $this->t('Delivery promises'),
      'value' => $this->formatPlural(count($enabled), '1 enabled policy', '@count enabled policies'),
      'severity' => RequirementSeverity::OK,
    ];
    $problems = array_merge($errors, $warnings);
    if ($problems !== []) {
      $requirement['severity'] = $errors !== [] ? RequirementSeverity::Error : RequirementSeverity::Warning;
      $requirement['description'] = [
        '#theme' => 'item_list',
        '#items' => $problems,
      ];
    }
    return ['commerce_delivery_promise' => $requirement];
  }

  /**
   * Checks that a policy's calendars exist and have business days.
   *
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   * @param \Drupal\Component\Render\MarkupInterface $link
   *   A link to the policy.
   * @param list<\Drupal\Core\StringTranslation\TranslatableMarkup> $errors
   *   Collects errors.
   */
  protected function checkCalendars(PromisePolicyInterface $policy, MarkupInterface $link, array &$errors): void {
    $ids = array_filter(array_unique(array_merge(
      [$policy->getCalendarId(), $policy->getTransit()['calendar']],
      array_column($policy->getShippingMethodTransits(), 'calendar'),
    )));
    $today = CalendarDate::fromDateTime(new \DateTimeImmutable('@' . $this->time->getCurrentTime()));
    foreach ($ids as $id) {
      try {
        $this->calendarCalculator->nextBusinessDay((string) $id, $today, TRUE);
      }
      catch (BusinessCalendarException $e) {
        $errors[] = $this->t('@policy cannot use business calendar %calendar: @message', [
          '@policy' => $link,
          '%calendar' => $id,
          '@message' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Warns when a policy's calendar is kept in another zone than its stores.
   *
   * The cutoff and the calendar's opening hours are both wall-clock times
   * read on the store's clock, so a calendar whose hours were written for
   * another zone (the US preset imports in New York) closes at the wrong
   * time of day for a store elsewhere. It errs in neither direction on its
   * own, which is why nothing else would point it out.
   *
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   * @param \Drupal\Component\Render\MarkupInterface $link
   *   A link to the policy.
   * @param list<\Drupal\Core\StringTranslation\TranslatableMarkup> $warnings
   *   Collects warnings.
   */
  protected function checkTimeZones(PromisePolicyInterface $policy, MarkupInterface $link, array &$warnings): void {
    $calendar = $this->entityTypeManager->getStorage('business_calendar')->load($policy->getCalendarId());
    if (!$calendar instanceof BusinessCalendarInterface) {
      return;
    }
    $zone = $calendar->getTimezoneId();
    $storage = $this->entityTypeManager->getStorage('commerce_store');
    $uuids = $policy->getStoreUuids();
    if ($uuids === []) {
      $ids = $storage->getQuery()->accessCheck(FALSE)->sort('store_id')->range(0, self::MAX_STORES)->execute();
      $stores = $storage->loadMultiple($ids);
    }
    else {
      $stores = $storage->loadByProperties(['uuid' => $uuids]);
    }
    $elsewhere = [];
    foreach ($stores as $store) {
      if ($store instanceof StoreInterface && $this->calculator->storeTimezone($store)->getName() !== $zone) {
        $elsewhere[] = $store->label() . ' (' . $this->calculator->storeTimezone($store)->getName() . ')';
      }
    }
    if ($elsewhere !== []) {
      $warnings[] = $this->t("@policy uses the business calendar %calendar, which is kept in the time zone %zone, for stores in other time zones: @stores. The cutoff and the calendar's opening hours are both read on the store's clock, so hours written for %zone close at the wrong time of day for these stores. Set the calendar's time zone to the store's, or limit the policy to stores in %zone.", [
        '@policy' => $link,
        '%calendar' => (string) $calendar->label(),
        '%zone' => $zone,
        '@stores' => implode(', ', $elsewhere),
      ]);
    }
  }

  /**
   * Checks that a policy's shipping methods still exist.
   *
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   * @param \Drupal\Component\Render\MarkupInterface $link
   *   A link to the policy.
   * @param list<\Drupal\Core\StringTranslation\TranslatableMarkup> $warnings
   *   Collects warnings.
   */
  protected function checkShippingMethods(PromisePolicyInterface $policy, MarkupInterface $link, array &$warnings): void {
    $uuids = array_column($policy->getShippingMethodTransits(), 'shipping_method');
    if ($uuids === []) {
      return;
    }
    if (!$this->entityTypeManager->hasDefinition('commerce_shipping_method')) {
      $warnings[] = $this->t('@policy has transit times for shipping methods, but Commerce Shipping is not installed; the default transit time is used.', ['@policy' => $link]);
      return;
    }
    $found = $this->entityTypeManager->getStorage('commerce_shipping_method')->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $uuids, 'IN')
      ->count()
      ->execute();
    $missing = count($uuids) - (int) $found;
    if ($missing > 0) {
      $warnings[] = $this->formatPlural($missing, '@policy has a transit time for a shipping method that no longer exists (or has another UUID on this site).', '@policy has transit times for @count shipping methods that no longer exist (or have other UUIDs on this site).', ['@policy' => $link]);
    }
  }

  /**
   * Returns the names of stores that no enabled policy applies to.
   *
   * @return list<string>
   *   Store names, as plain text.
   */
  protected function storesWithoutPolicy(): array {
    $storage = $this->entityTypeManager->getStorage('commerce_store');
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('store_id')->range(0, self::MAX_STORES)->execute();
    $names = [];
    foreach ($storage->loadMultiple($ids) as $store) {
      if ($store instanceof StoreInterface && $this->calculator->resolvePolicy($store) === NULL) {
        $names[] = (string) $store->label();
      }
    }
    return $names;
  }

}
