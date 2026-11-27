<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise_test;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;

/**
 * A clock that a test can set.
 */
final class FrozenTime implements TimeInterface {

  /**
   * The key-value collection.
   */
  public const COLLECTION = 'commerce_delivery_promise_test';

  /**
   * Constructs the clock.
   *
   * @param \Drupal\Component\Datetime\TimeInterface $inner
   *   The real clock.
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $keyValue
   *   Holds the frozen time.
   */
  public function __construct(
    protected TimeInterface $inner,
    protected KeyValueFactoryInterface $keyValue,
  ) {}

  /**
   * Stops the clock at a Unix timestamp; NULL starts it again.
   */
  public static function set(KeyValueFactoryInterface $key_value, ?int $timestamp): void {
    $timestamp === NULL
      ? $key_value->get(self::COLLECTION)->delete('now')
      : $key_value->get(self::COLLECTION)->set('now', $timestamp);
  }

  /**
   * The value last read, for when the store can no longer be read.
   */
  private ?int $last = NULL;

  /**
   * Returns the frozen time, or NULL.
   */
  private function frozen(): ?int {
    // Read every time, so a test can move the clock between two calls.
    try {
      $value = $this->keyValue->get(self::COLLECTION)->get('now');
    }
    catch (\Throwable) {
      // Core asks for the time in destructors at shutdown, after the
      // database connection has closed (Drupal 12 does, while writing its
      // cache collectors). The clock a test set is still the clock.
      return $this->last;
    }
    $this->last = is_int($value) ? $value : NULL;
    return $this->last;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestTime() {
    return $this->frozen() ?? $this->inner->getRequestTime();
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime() {
    return (float) ($this->frozen() ?? $this->inner->getRequestMicroTime());
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    return $this->frozen() ?? $this->inner->getCurrentTime();
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime() {
    return (float) ($this->frozen() ?? $this->inner->getCurrentMicroTime());
  }

}
