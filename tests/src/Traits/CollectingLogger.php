<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Traits;

use Drupal\Core\Logger\RfcLoggerTrait;
use Psr\Log\LoggerInterface;

/**
 * A logger that keeps what it is told, for assertions.
 */
final class CollectingLogger implements LoggerInterface {

  use RfcLoggerTrait;

  /**
   * The messages, with placeholders replaced, keyed by channel.
   *
   * @var array<string, list<string>>
   */
  public array $messages = [];

  /**
   * {@inheritdoc}
   *
   * @param mixed $level
   *   The level.
   * @param string|\Stringable $message
   *   The message.
   * @param array<string, mixed> $context
   *   The context.
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    $replacements = [];
    foreach ($context as $key => $value) {
      if (is_string($key) && in_array($key[0] ?? '', ['@', '%', ':'], TRUE) && is_scalar($value)) {
        $replacements[$key] = (string) $value;
      }
    }
    $this->messages[(string) ($context['channel'] ?? '')][] = strtr((string) $message, $replacements);
  }

}
