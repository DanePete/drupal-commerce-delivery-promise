<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Render;

use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\commerce_delivery_promise\Model\PromiseSegment;
use Drupal\commerce_delivery_promise\Model\PromiseTimeline;
use Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Builds the render arrays that show promises.
 *
 * A live promise is rendered twice over. The HTML says something that can
 * never become false, "Order by 14:00 CET on Mon 30 Nov to ship the same
 * day", so a page served from a cache to a browser without JavaScript is
 * still right. A data attribute carries the next deadlines with their
 * pre-formatted dates, from which the countdown script writes "Order within
 * 2 hours 14 minutes to ship today" and moves on to the next deadline when a
 * cutoff passes, however old the cached HTML is.
 *
 * The render array's max-age ends at the first deadline, so the render and
 * dynamic page caches rebuild it then, and its drupalSettings name the last
 * deadline it knows (or the end of a shorter max-age of what it was
 * calculated from, as for a promise withheld while a subscriber fails),
 * which PageCacheExpirySubscriber turns into the internal page cache's
 * expiry. Dates are formatted on the server with the policy's
 * translatable formats, in the page's language.
 */
class PromiseRenderer {

  use StringTranslationTrait;

  /**
   * The countdown library.
   */
  public const LIBRARY = 'commerce_delivery_promise/countdown';

  /**
   * The version of the data attribute's format.
   */
  public const PAYLOAD_VERSION = 1;

  /**
   * The date format of stored promises when no policy gives one.
   */
  public const STORED_DATE_FORMAT = 'D j M Y';

  /**
   * Constructs the renderer.
   *
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   Formats dates and times in the page's language.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Supplies "now".
   * @param \Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface $calculator
   *   Finds the policy whose date format stored promises are shown in.
   */
  public function __construct(
    protected DateFormatterInterface $dateFormatter,
    protected TimeInterface $time,
    protected DeliveryPromiseCalculatorInterface $calculator,
  ) {}

  /**
   * Builds a live promise with its countdown.
   *
   * @param \Drupal\commerce_delivery_promise\Model\PromiseResult $result
   *   The result.
   * @param string $label
   *   A label for the promise, such as a product or shipment title, printed
   *   by themes that show it (the default template does not).
   * @param bool $fresh
   *   Whether the render array is built for this request and never cached,
   *   such as the checkout review. The countdown script then takes the
   *   server's time at face value, correcting a visitor's clock that is
   *   slow or fast; otherwise it only corrects a clock that is provably slow.
   *   A fresh promise is made uncacheable, so the claim stays true.
   *
   * @return array<string, mixed>
   *   A render array; empty apart from cacheability when there is no
   *   promise, so that adding a policy or fixing a calendar refreshes it.
   */
  public function build(PromiseResult $result, string $label = '', bool $fresh = FALSE): array {
    $build = [];
    $cacheability = CacheableMetadata::createFromObject($result);
    // How long what the result was calculated from stays true, apart from
    // its deadlines: permanent, unless something such as a subscriber that
    // failed for a moment says otherwise.
    $lifetime = $cacheability->getCacheMaxAge();
    $now = $this->time->getCurrentTime();
    $timeline = $result->getTimeline()?->since(new \DateTimeImmutable('@' . $now));
    $policy = $result->policy;
    if ($timeline === NULL || $policy === NULL) {
      if ($result->getTimeline() !== NULL) {
        // Every deadline the result knows has passed: it was calculated for
        // an instant long gone. Nothing true can be said until it is again,
        // so no cache may keep the page as it is.
        $cacheability->setCacheMaxAge(0);
        $build['#attached'] = $this->expiry($now);
      }
      elseif ($lifetime !== Cache::PERMANENT) {
        // Withheld for a while, or for this request only: the internal page
        // cache, which ignores max-age, must not keep the page without its
        // promise for good. A max-age of 0 expires it at once, which
        // PageCacheExpirySubscriber turns into "do not cache".
        $build['#attached'] = $this->expiry($now + $lifetime);
      }
      $cacheability->applyTo($build);
      return $build;
    }
    $expires = $timeline->getExpiry()->getTimestamp();
    if ($lifetime !== Cache::PERMANENT) {
      // A subscriber's answer that holds for less, or (max-age 0, such as a
      // live stock lookup) only for this request.
      $expires = min($expires, $now + $lifetime);
    }

    $date_format = (string) $policy->getDisplaySetting('date_format');
    $segment = $timeline->current();
    $build = [
      '#theme' => 'commerce_delivery_promise',
      '#ship_text' => $this->shipText($segment, $timeline->timezone, $date_format, (string) $policy->getDisplaySetting('time_format')),
      '#arrival_text' => $this->arrivalText($segment, $date_format),
      '#backordered' => $segment->backordered,
      '#label' => $label,
      '#subject' => $result->subject,
      '#attributes' => [
        'data-delivery-promise' => Json::encode($this->payload($timeline, $policy, $now, $fresh)),
      ],
      '#attached' => ['library' => [self::LIBRARY]] + $this->expiry($expires),
    ];
    // Core's cache backends keep an item through the second its max-age
    // ends (they compare expire >= now), so it ends a second before the
    // deadline: a page built at the deadline already gets the next promise.
    // The timeline holds only deadlines after now, so this is never below 0.
    $cacheability->setCacheMaxAge($fresh ? 0 : Cache::mergeMaxAges($cacheability->getCacheMaxAge(), $timeline->secondsUntilChange($now) - 1));
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Returns the attachment that tells the page cache when a promise expires.
   *
   * PageCacheExpirySubscriber expires the page at the earliest of these.
   * The instant is keyed by a string: Drupal merges drupalSettings with
   * their integer keys kept, so with a list the second promise on a page
   * would replace the first one's instant instead of adding its own.
   *
   * @return array<string, array<string, array<string, array<string, int>>>>
   *   The #attached array.
   */
  protected function expiry(int $timestamp): array {
    return ['drupalSettings' => ['commerceDeliveryPromise' => ['expires' => ['t' . $timestamp => $timestamp]]]];
  }

  /**
   * Builds the promise of a whole, with its parts when they differ.
   *
   * @param \Drupal\commerce_delivery_promise\Model\PromiseResult $result
   *   The result of a cart, order or shipment.
   * @param bool $breakdown
   *   Whether to list the parts when their promises differ.
   * @param bool $fresh
   *   Whether the summary is built for this request and never cached; see
   *   build().
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function buildSummary(PromiseResult $result, bool $breakdown = TRUE, bool $fresh = FALSE): array {
    $whole = $this->build($result, '', $fresh);
    $cacheability = CacheableMetadata::createFromRenderArray($whole);
    $promised = isset($whole['#theme']);
    $children = array_filter($result->getChildren(), static fn (PromiseResult $child): bool => $child->getReason() !== PromiseResult::REASON_EXCLUDED);
    $parts = [];
    $shipments = FALSE;
    // Parts are listed when they would tell the reader something the whole
    // does not: they differ, or the whole has no promise because one of
    // them has none.
    if ($breakdown && count($children) > 1 && (!$promised || $result->partsDiffer())) {
      foreach ($children as $key => $child) {
        $shipments = $shipments || str_starts_with($key, 'shipment:');
        $part = $child->hasPromise() ? $this->build($child, $child->label, $fresh) : [];
        // merge() returns the merged metadata and leaves this one as it is.
        $cacheability = $cacheability->merge(CacheableMetadata::createFromRenderArray($part));
        $parts[$key] = [
          'label' => $child->label,
          'promise' => $part,
          'unavailable' => !isset($part['#theme']),
        ];
      }
    }
    if (!$promised && $parts === []) {
      $build = [];
      $cacheability->applyTo($build);
      return $build;
    }
    $build = [
      '#theme' => 'commerce_delivery_promise_summary',
      '#promise' => $whole,
      '#parts' => $parts,
      '#parts_title' => $shipments ? $this->t('Delivery by shipment') : $this->t('Delivery by item'),
      '#incomplete' => !$promised,
      '#subject' => $result->subject,
    ];
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Builds a promise stored on a placed order.
   *
   * @param \Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem $item
   *   The stored promise.
   * @param string $date_format
   *   A PHP date format.
   * @param string $label
   *   A label, such as the shipment title.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function buildStored(DeliveryPromiseItem $item, string $date_format, string $label = ''): array {
    $ship = $item->getShipDate();
    if ($ship === NULL) {
      return [];
    }
    $earliest = $item->getDeliveryEarliest();
    $latest = $item->getDeliveryLatest();
    $arrival = NULL;
    if ($earliest !== NULL && $latest !== NULL) {
      $arrival = $earliest->equals($latest)
        ? $this->t('Promised to arrive on @date.', ['@date' => $this->formatDate($earliest, $date_format)])
        : $this->t('Promised to arrive between @earliest and @latest.', [
          '@earliest' => $this->formatDate($earliest, $date_format),
          '@latest' => $this->formatDate($latest, $date_format),
        ]);
    }
    return [
      '#theme' => 'commerce_delivery_promise_stored',
      '#ship_text' => $this->t('Promised to ship on @date.', ['@date' => $this->formatDate($ship, $date_format)]),
      '#arrival_text' => $arrival,
      '#backordered' => $item->isBackordered(),
      '#label' => $label,
      '#scope' => $item->getScope(),
    ];
  }

  /**
   * Returns the date format an order's stored promises are shown in.
   *
   * The store's policy's own format for placed orders, which records read
   * long after they are made need, with the year.
   */
  public function storedDateFormat(OrderInterface $order, CacheableMetadata $cacheability): string {
    $store = $order->getStore();
    $policy = $store !== NULL ? $this->calculator->resolvePolicy($store) : NULL;
    $cacheability->addCacheTags(['config:commerce_delivery_promise_policy_list']);
    if ($policy === NULL) {
      return self::STORED_DATE_FORMAT;
    }
    $cacheability->addCacheableDependency($policy);
    return (string) $policy->getDisplaySetting('stored_date_format');
  }

  /**
   * Formats a calendar date with a PHP date format, in the page language.
   *
   * The date is formatted as midnight UTC in UTC, so no time zone can turn
   * it into the day before.
   */
  public function formatDate(CalendarDate $date, string $format, ?string $langcode = NULL): string {
    $timestamp = $date->atMinutes(new \DateTimeZone('UTC'))->getTimestamp();
    return $this->dateFormatter->format($timestamp, 'custom', $format, 'UTC', $langcode);
  }

  /**
   * Returns the arrival sentence of a segment, or NULL without a window.
   */
  public function arrivalText(PromiseSegment $segment, string $date_format): ?TranslatableMarkup {
    $earliest = $segment->deliveryEarliest;
    $latest = $segment->deliveryLatest;
    if ($earliest === NULL || $latest === NULL) {
      return NULL;
    }
    if ($earliest->equals($latest)) {
      return $this->t('Arrives @date.', ['@date' => $this->formatDate($earliest, $date_format)]);
    }
    return $this->t('Arrives @earliest – @latest.', [
      '@earliest' => $this->formatDate($earliest, $date_format),
      '@latest' => $this->formatDate($latest, $date_format),
    ]);
  }

  /**
   * Returns an arrival sentence as plain text, or NULL without a window.
   *
   * For output that is escaped later by whatever prints it: the countdown
   * script's textContent and rate descriptions, which Twig escapes. The
   * dates are put in after translation, so nothing is escaped here.
   */
  public function arrivalPlain(PromiseSegment $segment, string $date_format): ?string {
    $earliest = $segment->deliveryEarliest;
    $latest = $segment->deliveryLatest;
    if ($earliest === NULL || $latest === NULL) {
      return NULL;
    }
    // Private-use characters stand in for the dates: they pass through the
    // translation and its placeholder escaping unchanged.
    $first = "\u{E000}";
    $second = "\u{E001}";
    if ($earliest->equals($latest)) {
      return str_replace($first, $this->formatDate($earliest, $date_format), (string) $this->t('Arrives @date.', ['@date' => $first]));
    }
    return str_replace(
      [$first, $second],
      [$this->formatDate($earliest, $date_format), $this->formatDate($latest, $date_format)],
      (string) $this->t('Arrives @earliest – @latest.', ['@earliest' => $first, '@latest' => $second]),
    );
  }

  /**
   * Returns a ship date sentence as plain text; see arrivalPlain().
   */
  public function shipPlain(CalendarDate $date, string $date_format): string {
    $marker = "\u{E000}";
    return str_replace($marker, $this->formatDate($date, $date_format), (string) $this->t('Ships on @date.', ['@date' => $marker]));
  }

  /**
   * Returns the sentence served before the script runs, true at any time.
   */
  public function shipText(PromiseSegment $segment, \DateTimeZone $timezone, string $date_format, string $time_format): TranslatableMarkup {
    $deadline = $segment->deadline->setTimezone($timezone);
    $ship = $this->formatDate($segment->shipDate, $date_format);
    $day = CalendarDate::fromDateTime($deadline);
    if ($deadline == $day->atMinutes($timezone)) {
      // A deadline at the first instant of a day, a cutoff at 24:00, reads
      // as the end of the day before, not as "00:00 tomorrow". It is
      // compared with the day's first instant rather than with "00:00",
      // because a night with no midnight (clocks jumping from 00:00 to
      // 01:00) starts at 01:00.
      $day = $day->addDays(-1);
      $args = ['@date' => $this->formatDate($day, $date_format), '@ship_date' => $ship];
      return $day->equals($segment->shipDate)
        ? $this->t('Order by the end of @date to ship the same day.', $args)
        : $this->t('Order by the end of @date to ship on @ship_date.', $args);
    }
    $args = [
      '@time' => $this->dateFormatter->format($deadline->getTimestamp(), 'custom', $time_format, $timezone->getName()),
      '@date' => $this->formatDate($day, $date_format),
      '@ship_date' => $ship,
    ];
    return $day->equals($segment->shipDate)
      ? $this->t('Order by @time on @date to ship the same day.', $args)
      : $this->t('Order by @time on @date to ship on @ship_date.', $args);
  }

  /**
   * Builds the data the countdown script reads.
   *
   * Dates are pre-formatted here, in the page's language and with the
   * policy's translatable format, so the script never formats a date; it
   * only decides between "today", "tomorrow" and the formatted date, and
   * how long remains.
   *
   * @return array<string, mixed>
   *   The payload: v (format version), tz (the time zone of "today"),
   *   generated (when it was built), countdown (seconds before a deadline at
   *   which the countdown shows; 0 never), segments (each [deadline, ship
   *   date, index into arrival or -1, backordered 0 or 1]), ship (formatted
   *   ship dates keyed by ISO date) and arrival (arrival sentences). All
   *   texts are plain, for textContent, and are escaped once, by the page
   *   that prints them. fresh (1 or absent) says that the page is built for
   *   each request, so generated is the server's exact time when it is read.
   */
  public function payload(PromiseTimeline $timeline, PromisePolicyInterface $policy, int $now, bool $fresh = FALSE): array {
    $date_format = (string) $policy->getDisplaySetting('date_format');
    $ship = [];
    $arrival = [];
    $segments = [];
    foreach ($timeline->getSegments() as $segment) {
      $iso = $segment->shipDate->toString();
      $ship[$iso] ??= $this->formatDate($segment->shipDate, $date_format);
      $index = -1;
      $text = $this->arrivalPlain($segment, $date_format);
      if ($text !== NULL) {
        $index = array_search($text, $arrival, TRUE);
        if ($index === FALSE) {
          $arrival[] = $text;
          $index = count($arrival) - 1;
        }
      }
      $segments[] = [$segment->deadline->getTimestamp(), $iso, $index, $segment->backordered ? 1 : 0];
    }
    return [
      'v' => self::PAYLOAD_VERSION,
      'tz' => $timeline->timezone->getName(),
      'generated' => $now,
      'countdown' => ((int) $policy->getDisplaySetting('countdown_hours')) * 3600,
      'segments' => $segments,
      'ship' => $ship,
      'arrival' => $arrival,
    ] + ($fresh ? ['fresh' => 1] : []);
  }

}
