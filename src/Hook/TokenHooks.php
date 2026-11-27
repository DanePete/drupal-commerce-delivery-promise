<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Hook;

use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce_delivery_promise\Render\PromiseRenderer;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Tokens for the promise stored on an order, for emails and messages.
 *
 * Tokens read only what was stored when the order was placed, so an email
 * sent or resent later says what the customer was told. On an order with
 * no stored promise (a cart, or an order placed without one) they are
 * empty.
 */
class TokenHooks {

  use StringTranslationTrait;

  /**
   * The date tokens and the stored property each reads.
   */
  protected const DATE_TOKENS = [
    'delivery-ship-date' => 'ship',
    'delivery-earliest' => 'earliest',
    'delivery-latest' => 'latest',
    'delivery-window' => 'window',
  ];

  /**
   * Constructs the token hooks.
   *
   * @param \Drupal\commerce_delivery_promise\Render\PromiseRenderer $renderer
   *   Formats the dates.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads date formats named in tokens.
   */
  public function __construct(
    protected PromiseRenderer $renderer,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_token_info().
   *
   * @return array<string, mixed>
   *   The token definitions.
   */
  #[Hook('token_info')]
  public function tokenInfo(): array {
    // Named formats such as "long" end in a time, which for a date with no
    // time of day prints a meaningless "00:00".
    $format = $this->t('Add a date format to choose how it is written, such as <code>:html_date</code> or <code>:custom:l j F Y</code>. Use a format without a time of day: the time part of named formats such as <code>:long</code> reads 00:00 here.');
    $info = [];
    $info['tokens']['commerce_order']['delivery-promise'] = [
      'name' => $this->t('Delivery promise'),
      'description' => $this->t('The promise stored when the order was placed, as sentences: "Promised to ship on Mon 30 Nov 2026. Promised to arrive between Wed 2 Dec 2026 and Fri 4 Dec 2026."'),
    ];
    $info['tokens']['commerce_order']['delivery-ship-date'] = [
      'name' => $this->t('Promised ship date'),
      'description' => $this->t('The ship date promised when the order was placed.') . ' ' . $format,
      'dynamic' => TRUE,
    ];
    $info['tokens']['commerce_order']['delivery-earliest'] = [
      'name' => $this->t('Promised earliest delivery date'),
      'description' => $this->t('The first day of the delivery window promised when the order was placed.') . ' ' . $format,
      'dynamic' => TRUE,
    ];
    $info['tokens']['commerce_order']['delivery-latest'] = [
      'name' => $this->t('Promised latest delivery date'),
      'description' => $this->t('The last day of the delivery window promised when the order was placed.') . ' ' . $format,
      'dynamic' => TRUE,
    ];
    $info['tokens']['commerce_order']['delivery-window'] = [
      'name' => $this->t('Promised delivery window'),
      'description' => $this->t('The delivery window promised when the order was placed, such as "Wed 2 Dec 2026 – Fri 4 Dec 2026".') . ' ' . $format,
      'dynamic' => TRUE,
    ];
    return $info;
  }

  /**
   * Implements hook_tokens().
   *
   * @param string $type
   *   The token type.
   * @param array<string, string> $tokens
   *   The tokens to replace, keyed by name.
   * @param array<string, mixed> $data
   *   The token data.
   * @param array<string, mixed> $options
   *   The replacement options.
   * @param \Drupal\Core\Render\BubbleableMetadata $bubbleable_metadata
   *   Collects cacheability.
   *
   * @return array<string, string|\Drupal\Component\Render\MarkupInterface>
   *   The replacements. Sentences come back as markup, already escaped, so
   *   the token service does not escape them twice.
   */
  #[Hook('tokens')]
  public function tokens(string $type, array $tokens, array $data, array $options, BubbleableMetadata $bubbleable_metadata): array {
    if ($type !== 'commerce_order' || !($data['commerce_order'] ?? NULL) instanceof OrderInterface) {
      return [];
    }
    $order = $data['commerce_order'];
    $bubbleable_metadata->addCacheableDependency($order);
    $langcode = isset($options['langcode']) && is_string($options['langcode']) ? $options['langcode'] : NULL;
    $item = StoredPromises::forOrder($order);
    $cacheability = new CacheableMetadata();
    $default_format = $this->renderer->storedDateFormat($order, $cacheability);
    $bubbleable_metadata->addCacheableDependency($cacheability);

    $replacements = [];
    foreach ($tokens as $name => $original) {
      [$base, $format] = $this->split($name);
      if ($base === 'delivery-promise' && $format === NULL) {
        $replacements[$original] = $item === NULL ? '' : $this->sentences($item->getShipDate(), $item->getDeliveryEarliest(), $item->getDeliveryLatest(), $default_format, $langcode);
        continue;
      }
      if (!isset(self::DATE_TOKENS[$base])) {
        continue;
      }
      if ($item === NULL) {
        $replacements[$original] = '';
        continue;
      }
      $pattern = $format === NULL ? $default_format : $this->pattern($format, $bubbleable_metadata);
      if ($pattern === NULL) {
        continue;
      }
      $replacements[$original] = match (self::DATE_TOKENS[$base]) {
        'ship' => $this->format($item->getShipDate(), $pattern, $langcode),
        'earliest' => $this->format($item->getDeliveryEarliest(), $pattern, $langcode),
        'latest' => $this->format($item->getDeliveryLatest(), $pattern, $langcode),
        default => $this->window($item->getDeliveryEarliest(), $item->getDeliveryLatest(), $pattern, $langcode),
      };
    }
    return $replacements;
  }

  /**
   * Splits "delivery-ship-date:custom:D j M" into its name and format.
   *
   * @return array{0: string, 1: string|null}
   *   The token name and the format part, or NULL without one.
   */
  protected function split(string $name): array {
    $parts = explode(':', $name, 2);
    return [$parts[0], $parts[1] ?? NULL];
  }

  /**
   * Resolves a token's format part to a PHP date format.
   *
   * @return string|null
   *   The pattern, or NULL when it names no date format.
   */
  protected function pattern(string $format, BubbleableMetadata $bubbleable_metadata): ?string {
    if (str_starts_with($format, 'custom:')) {
      $pattern = substr($format, 7);
      return $pattern === '' ? NULL : $pattern;
    }
    $date_format = $this->entityTypeManager->getStorage('date_format')->load($format);
    if (!$date_format instanceof DateFormatInterface) {
      return NULL;
    }
    $bubbleable_metadata->addCacheableDependency($date_format);
    return $date_format->getPattern();
  }

  /**
   * Formats an optional date.
   */
  protected function format(?CalendarDate $date, string $pattern, ?string $langcode): string {
    return $date === NULL ? '' : $this->renderer->formatDate($date, $pattern, $langcode);
  }

  /**
   * Formats a delivery window.
   */
  protected function window(?CalendarDate $earliest, ?CalendarDate $latest, string $pattern, ?string $langcode): string|MarkupInterface {
    if ($earliest === NULL || $latest === NULL) {
      return '';
    }
    if ($earliest->equals($latest)) {
      return $this->format($earliest, $pattern, $langcode);
    }
    return $this->t('@earliest – @latest', [
      '@earliest' => $this->format($earliest, $pattern, $langcode),
      '@latest' => $this->format($latest, $pattern, $langcode),
    ], ['langcode' => $langcode]);
  }

  /**
   * Writes the stored promise as sentences.
   */
  protected function sentences(?CalendarDate $ship, ?CalendarDate $earliest, ?CalendarDate $latest, string $pattern, ?string $langcode): string|MarkupInterface {
    if ($ship === NULL) {
      return '';
    }
    $options = ['langcode' => $langcode];
    $ship_text = $this->t('Promised to ship on @date.', ['@date' => $this->format($ship, $pattern, $langcode)], $options);
    if ($earliest === NULL || $latest === NULL) {
      return $ship_text;
    }
    $arrival_text = $earliest->equals($latest)
      ? $this->t('Promised to arrive on @date.', ['@date' => $this->format($earliest, $pattern, $langcode)], $options)
      : $this->t('Promised to arrive between @earliest and @latest.', [
        '@earliest' => $this->format($earliest, $pattern, $langcode),
        '@latest' => $this->format($latest, $pattern, $langcode),
      ], $options);
    // Markup placeholders are not escaped again, so each sentence keeps the
    // escaping of its own dates.
    return $this->t('@ship @arrival', ['@ship' => $ship_text, '@arrival' => $arrival_text], $options + ['context' => 'Delivery promise sentences']);
  }

}
