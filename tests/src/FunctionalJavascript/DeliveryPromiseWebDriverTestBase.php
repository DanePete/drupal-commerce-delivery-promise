<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\FunctionalJavascript;

use Drupal\commerce_delivery_promise_test\FrozenTime;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\commerce_delivery_promise\Traits\PromiseFixturesTrait;
use Drupal\user\RoleInterface;

/**
 * Base class for the module's browser tests with JavaScript.
 *
 * The same fixture as the browser tests: a store in Chicago, a calendar of
 * US federal holidays, and the site's clock stopped at Monday 30 November
 * 2026, 10:00 in Chicago. The browser's clock is separate; tests replace it
 * through Drupal.commerceDeliveryPromise.now.
 */
abstract class DeliveryPromiseWebDriverTestBase extends WebDriverTestBase {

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

  /**
   * Sets the browser's clock for the countdown and updates every promise.
   *
   * The visitor is in the store's time zone, unless a test says otherwise,
   * and the clock is measured against each page's own time again, as when a
   * page loads (resync()).
   */
  protected function setBrowserClock(string $time): void {
    $milliseconds = $this->at($time)->getTimestamp() * 1000;
    $this->getSession()->executeScript("Drupal.commerceDeliveryPromise.now = () => $milliseconds; Drupal.commerceDeliveryPromise.visitorTimezone = () => 'America/Chicago'; Drupal.commerceDeliveryPromise.resync();");
  }

  /**
   * Waits until an element's text is exactly a string.
   */
  protected function waitForText(string $selector, string $text): void {
    $condition = sprintf('document.querySelector(%s) && document.querySelector(%s).textContent.trim() === %s', json_encode($selector), json_encode($selector), json_encode($text));
    if (!$this->getSession()->wait(10000, $condition)) {
      $actual = (string) $this->getSession()->evaluateScript(sprintf('document.querySelector(%s) ? document.querySelector(%s).textContent.trim() : "(missing)"', json_encode($selector), json_encode($selector)));
      $this->fail(sprintf('"%s" reads "%s", not "%s".', $selector, $actual, $text));
    }
    $this->addToAssertionCount(1);
  }

}
