<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Functional;

use Drupal\commerce_delivery_promise_test\FrozenTime;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\commerce_delivery_promise\Traits\PromiseFixturesTrait;
use Drupal\user\RoleInterface;

/**
 * Base class for the module's browser tests.
 *
 * A store in Chicago with a calendar of US federal holidays and a policy
 * with a 14:00 cutoff; the site's clock is stopped at Monday 30 November
 * 2026, 10:00 in Chicago, unless a test moves it.
 */
abstract class DeliveryPromiseBrowserTestBase extends BrowserTestBase {

  use PromiseFixturesTrait;

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'block',
    'business_calendar',
    'commerce_cart',
    'commerce_checkout',
    'commerce_delivery_promise',
    'commerce_delivery_promise_test',
    'commerce_product',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The store.
   */
  protected StoreInterface $store;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('commerce_price.currency_importer')->import('USD');
    $this->store = $this->createStoreIn('America/Chicago');
    $this->createCalendar('acme', 'America/Chicago');
    $this->grantRolePermissions(RoleInterface::ANONYMOUS_ID, ['view commerce_product']);
    $this->grantRolePermissions(RoleInterface::AUTHENTICATED_ID, ['view commerce_product']);
    $this->freeze('2026-11-30 10:00');
  }

  /**
   * Stops the site's clock at a wall-clock time in Chicago.
   */
  protected function freeze(string $time): void {
    FrozenTime::set($this->container->get('keyvalue'), $this->at($time)->getTimestamp());
  }

}
