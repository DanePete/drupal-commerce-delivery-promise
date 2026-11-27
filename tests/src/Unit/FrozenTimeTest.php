<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Unit;

use Drupal\commerce_delivery_promise_test\FrozenTime;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the tests' clock, which must outlive the database at shutdown.
 *
 * Drupal 12 asks for the time in destructors that run after the database
 * connection has closed; a clock that let that error through ended every
 * browser test there with a TypeError.
 */
#[CoversClass(FrozenTime::class)]
#[Group('commerce_delivery_promise')]
final class FrozenTimeTest extends UnitTestCase {

  /**
   * The frozen time survives a store that can no longer be read.
   */
  public function testStoreGone(): void {
    $reads = 0;
    $store = $this->createStub(KeyValueStoreInterface::class);
    $store->method('get')->willReturnCallback(static function () use (&$reads): int {
      if (++$reads > 1) {
        throw new \TypeError('StatementPrefetchIterator::__construct(): Argument #1 ($clientConnection) must be of type object, null given');
      }
      return 1796054400;
    });
    $factory = $this->createStub(KeyValueFactoryInterface::class);
    $factory->method('get')->willReturn($store);
    $inner = $this->createStub(TimeInterface::class);
    $inner->method('getCurrentTime')->willReturn(1);

    $clock = new FrozenTime($inner, $factory);
    $this->assertSame(1796054400, $clock->getCurrentTime());
    $this->assertSame(1796054400, $clock->getCurrentTime());
    $this->assertSame(1796054400.0, $clock->getCurrentMicroTime());
  }

  /**
   * Without a frozen time, and without a store, it is the real clock.
   */
  public function testStoreGoneUnfrozen(): void {
    $store = $this->createStub(KeyValueStoreInterface::class);
    $store->method('get')->willThrowException(new \RuntimeException('Gone.'));
    $factory = $this->createStub(KeyValueFactoryInterface::class);
    $factory->method('get')->willReturn($store);
    $inner = $this->createStub(TimeInterface::class);
    $inner->method('getCurrentTime')->willReturn(42);
    $this->assertSame(42, (new FrozenTime($inner, $factory))->getCurrentTime());
  }

}
