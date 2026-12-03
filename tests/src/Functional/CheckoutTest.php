<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Functional;

use Drupal\commerce_checkout\Entity\CheckoutFlow;
use Drupal\commerce_delivery_promise\Plugin\Commerce\CheckoutPane\DeliveryPromisePane;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_delivery_promise_test\EventSubscriber\WarehouseSubscriber;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderType;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Test\AssertMailTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the promise through the cart, checkout, completion and receipt.
 */
#[CoversClass(DeliveryPromisePane::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class CheckoutTest extends DeliveryPromiseBrowserTestBase {

  use AssertMailTrait;

  /**
   * A guest checkout from cart to receipt.
   */
  public function testCheckout(): void {
    $this->createPolicy();
    $this->createCalendar('northwind', 'America/Chicago');
    \Drupal::state()->set(WarehouseSubscriber::STATE, [
      'warehouses' => ['NW-' => ['calendar' => 'northwind', 'cutoff' => '12:00']],
    ]);
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $lamp = $this->createVariation('NW-LAMP', [$this->store]);

    $order_type = OrderType::load('default');
    $this->assertNotNull($order_type);
    $order_type->setReceiptSubject('Order [commerce_order:order_number] ships [commerce_order:delivery-ship-date]')->save();
    $flow = CheckoutFlow::load('default');
    $this->assertNotNull($flow);
    $configuration = $flow->get('configuration');
    $configuration['panes']['completion_message']['message']['value'] = 'Thank you. [commerce_order:delivery-promise]';
    $flow->set('configuration', $configuration)->save();

    foreach ([$tee, $lamp] as $variation) {
      $this->drupalGet($this->productUrl($variation));
      $this->submitForm([], 'Add to cart');
    }

    // The cart: Northwind's noon cutoff decides; each line is listed.
    $this->drupalGet('cart');
    $this->assertSession()->elementTextEquals('css', '.delivery-promise-summary__title', 'Delivery estimate');
    $this->assertSession()->elementTextEquals('css', '.delivery-promise--order [data-delivery-promise-ship]', 'Order by 12:00 CST on Mon 30 Nov to ship the same day.');
    $this->assertSession()->elementTextContains('css', '.delivery-promise-summary__parts summary', 'Delivery by item');
    $this->assertSession()->elementsCount('css', '.delivery-promise-summary__part', 2);
    $this->assertSession()->elementTextContains('css', '.delivery-promise-summary__parts', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');

    $this->submitForm([], 'Checkout');
    $this->submitForm([], 'Continue as Guest');
    $this->submitOrderInformation();

    // Review: the pane shows what placing the order now promises.
    $this->assertSession()->elementTextContains('css', 'fieldset[data-drupal-selector="edit-commerce-delivery-promise"] legend', 'Delivery');
    $this->assertSession()->elementTextEquals('css', '[data-drupal-selector="edit-commerce-delivery-promise"] .delivery-promise--order [data-delivery-promise-ship]', 'Order by 12:00 CST on Mon 30 Nov to ship the same day.');

    // Placed at 11:30, before both cutoffs.
    $this->freeze('2026-11-30 11:30');
    $this->submitForm([], 'Complete checkout');
    $this->assertSession()->pageTextContains('Thank you. Promised to ship on Mon 30 Nov 2026. Promised to arrive between Wed 2 Dec 2026 and Fri 4 Dec 2026.');

    $order = Order::load(1);
    $this->assertNotNull($order);
    $this->assertSame('2026-11-30', (string) StoredPromises::forOrder($order)?->getShipDate());
    $this->assertCount(3, StoredPromises::all($order));
    $mails = $this->getMails(['id' => 'commerce_order_receipt']);
    $this->assertCount(1, $mails);
    $this->assertSame('Order 1 ships Mon 30 Nov 2026', $mails[0]['subject']);

    // The admin order page shows the stored promise.
    $this->drupalLogin($this->drupalCreateUser(['administer commerce_order', 'access commerce administration pages']));
    $this->drupalGet($order->toUrl());
    $this->assertSession()->pageTextContains('Promised to ship on Mon 30 Nov 2026.');
  }

  /**
   * The pane is not shown when nothing can be promised.
   */
  public function testNoPolicy(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $this->drupalGet($this->productUrl($tee));
    $this->submitForm([], 'Add to cart');
    $this->drupalGet('cart');
    $this->assertSession()->elementNotExists('css', '.delivery-promise-summary');
    $this->submitForm([], 'Checkout');
    $this->submitForm([], 'Continue as Guest');
    $this->submitOrderInformation();
    $this->assertSession()->pageTextContains('Review');
    $this->assertSession()->elementNotExists('css', '[data-drupal-selector="edit-commerce-delivery-promise"]');
  }

  /**
   * A cutoff that passes while the customer reads the review step is caught.
   *
   * The customer is shown "ships today"; the server checks again when they
   * complete checkout, and the order is not placed under a promise that has
   * stopped being true.
   */
  public function testCutoffPassesOnReviewStep(): void {
    $this->createPolicy();
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $this->goToReview($tee);
    $this->freeze('2026-11-30 13:50');
    $this->getSession()->reload();

    // The review step is built for the request: its payload says so, and
    // the promise is never cached.
    $payload = json_decode((string) $this->getSession()->getPage()->find('css', '[data-drupal-selector="edit-commerce-delivery-promise"] [data-delivery-promise]')?->getAttribute('data-delivery-promise'), TRUE);
    $this->assertSame(1, $payload['fresh']);
    $this->assertSame($this->at('2026-11-30 13:50')->getTimestamp(), $payload['generated']);
    $this->assertSame('Order by 14:00 CST on Mon 30 Nov to ship the same day.', $this->getSession()->getPage()->find('css', '[data-drupal-selector="edit-commerce-delivery-promise"] [data-delivery-promise-ship]')?->getText());

    // The cutoff passes while the page is open.
    $this->freeze('2026-11-30 14:05');
    $this->submitForm([], 'Complete checkout');
    $this->assertSession()->pageTextContains('The delivery estimate changed while you were checking out');
    $this->assertSame(0, \Drupal::entityTypeManager()->getStorage('commerce_order')->getQuery()->accessCheck(FALSE)->condition('state', 'draft', '<>')->count()->execute(), 'Nothing was placed.');
    $this->assertSession()->elementTextEquals('css', '[data-drupal-selector="edit-commerce-delivery-promise"] [data-delivery-promise-ship]', 'Order by 14:00 CST on Tue 1 Dec to ship the same day.');

    // Having seen the new promise, the customer completes the order.
    $this->submitForm([], 'Complete checkout');
    $order = Order::load(1);
    $this->assertNotNull($order);
    $this->assertSame('completed', $order->getState()->getId());
    $this->assertSame('2026-12-01', (string) StoredPromises::forOrder($order)?->getShipDate());
  }

  /**
   * A cutoff that changes one item's promise, and not the order's, is caught.
   *
   * The lamp ships from a warehouse with a later cutoff and three days of
   * handling, so it decides the order's promise; the tee's own promise,
   * listed beside it, changes at 14:00 while the order's does not.
   */
  public function testItemPromiseChangesOnReviewStep(): void {
    $this->createPolicy();
    \Drupal::state()->set(WarehouseSubscriber::STATE, [
      'warehouses' => ['NW-' => ['cutoff' => '16:00', 'handling' => 3]],
    ]);
    foreach ([$this->createVariation('ACME-TEE', [$this->store]), $this->createVariation('NW-LAMP', [$this->store])] as $variation) {
      $this->drupalGet($this->productUrl($variation));
      $this->submitForm([], 'Add to cart');
    }
    $this->drupalGet('cart');
    $this->submitForm([], 'Checkout');
    $this->submitForm([], 'Continue as Guest');
    $this->submitOrderInformation();
    $this->assertSession()->elementTextEquals('css', '[data-drupal-selector="edit-commerce-delivery-promise"] .delivery-promise--order [data-delivery-promise-ship]', 'Order by 16:00 CST on Mon 30 Nov to ship on Thu 3 Dec.');
    $this->assertSession()->elementTextContains('css', '[data-drupal-selector="edit-commerce-delivery-promise"] .delivery-promise-summary__parts', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');

    $this->freeze('2026-11-30 14:05');
    $this->submitForm([], 'Complete checkout');
    $this->assertSession()->pageTextContains('The delivery estimate changed while you were checking out');
    $this->assertSame(0, \Drupal::entityTypeManager()->getStorage('commerce_order')->getQuery()->accessCheck(FALSE)->condition('state', 'draft', '<>')->count()->execute(), 'Nothing was placed.');
    $this->assertSession()->elementTextContains('css', '[data-drupal-selector="edit-commerce-delivery-promise"] .delivery-promise-summary__parts', 'Order by 14:00 CST on Tue 1 Dec to ship the same day.');
  }

  /**
   * The promise is calculated on the step that shows it, not on the others.
   */
  public function testCalculatedOnlyOnItsOwnStep(): void {
    $this->createPolicy();
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $this->drupalGet($this->productUrl($tee));
    $this->submitForm([], 'Add to cart');
    $this->drupalGet('cart');
    $this->submitForm([], 'Checkout');
    $this->submitForm([], 'Continue as Guest');
    $calculations = static fn (): int => (int) \Drupal::state()->get(WarehouseSubscriber::COUNT_ORDER, 0);
    \Drupal::state()->resetCache();
    $before = $calculations();
    $this->getSession()->reload();
    \Drupal::state()->resetCache();
    $this->assertSession()->pageTextContains('Order information');
    $this->assertSame($before, $calculations(), 'The order information step calculates no promise for the order.');

    $this->submitOrderInformation();
    \Drupal::state()->resetCache();
    $this->assertGreaterThan($before, $calculations(), 'The review step does.');
  }

  /**
   * Adds a variation to the cart and goes to the review step as a guest.
   */
  private function goToReview(ProductVariationInterface $variation): void {
    $this->drupalGet($this->productUrl($variation));
    $this->submitForm([], 'Add to cart');
    $this->drupalGet('cart');
    $this->submitForm([], 'Checkout');
    $this->submitForm([], 'Continue as Guest');
    $this->submitOrderInformation();
  }

  /**
   * Fills in the order information step as a guest.
   */
  private function submitOrderInformation(): void {
    $this->submitForm([
      'contact_information[email]' => 'guest@example.test',
      'contact_information[email_confirm]' => 'guest@example.test',
      'billing_information[profile][address][0][address][given_name]' => 'Northwind',
      'billing_information[profile][address][0][address][family_name]' => 'Traders',
      'billing_information[profile][address][0][address][address_line1]' => '2 Example Road',
      'billing_information[profile][address][0][address][postal_code]' => '53597',
      'billing_information[profile][address][0][address][locality]' => 'Springfield',
      'billing_information[profile][address][0][address][administrative_area]' => 'WI',
    ], 'Continue to review');
  }

}
