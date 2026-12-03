<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\commerce_delivery_promise\EventSubscriber\OrderPlacementSubscriber;
use Drupal\commerce_delivery_promise\Plugin\Commerce\CheckoutPane\DeliveryPromisePane;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_payment\Entity\PaymentGateway;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests checkout with a payment step between the review and the order.
 *
 * With a payment gateway, completing the review step does not place the
 * order: the payment step, the next request, does. A cutoff can pass in
 * between, after the review step was checked and before the order is
 * placed.
 */
#[CoversClass(DeliveryPromisePane::class)]
#[CoversClass(OrderPlacementSubscriber::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class CheckoutPaymentTest extends DeliveryPromiseBrowserTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['commerce_payment'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    PaymentGateway::create([
      'id' => 'cash',
      'label' => 'Cash',
      'plugin' => 'manual',
      'configuration' => [
        'collect_billing_information' => FALSE,
        'display_label' => 'Cash on delivery',
        'instructions' => ['value' => 'Pay the courier.', 'format' => 'plain_text'],
      ],
    ])->save();
    $this->createPolicy();
  }

  /**
   * A cutoff that passes on the way to the payment step is told, not hidden.
   *
   * The customer completes the review step a second before the cutoff,
   * under "ships today"; the order is placed a moment later, after it, and
   * ships tomorrow. The stored promise is the server's, for the instant the
   * order was placed, and the customer is told on the completion page that
   * it is not the one they were shown.
   */
  public function testCutoffPassesBeforePayment(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $this->freeze('2026-11-30 13:59');
    $this->drupalGet($this->productUrl($tee));
    $this->submitForm([], 'Add to cart');
    $this->drupalGet('cart');
    $this->submitForm([], 'Checkout');
    $this->submitForm([], 'Continue as Guest');
    $this->submitForm([
      'contact_information[email]' => 'guest@example.test',
      'contact_information[email_confirm]' => 'guest@example.test',
    ], 'Continue to review');
    $this->assertSession()->elementTextEquals('css', '[data-drupal-selector="edit-commerce-delivery-promise"] [data-delivery-promise-ship]', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');

    // The review step is completed before the cutoff; the redirect to the
    // payment step, which places the order, arrives after it.
    $this->freeze('2026-11-30 13:59:59');
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $client = $driver->getClient();
    $client->followRedirects(FALSE);
    // A redirect's body carries a meta refresh, which the test browser would
    // otherwise follow at once.
    $this->maximumMetaRefreshCount = 0;
    $this->submitForm([], 'Pay and complete purchase');
    $this->assertSession()->statusCodeEquals(303);
    $this->freeze('2026-11-30 14:00:01');
    $client->followRedirects(TRUE);
    $client->followRedirect();

    $this->assertSession()->pageTextContains('Pay the courier.');
    $order = Order::load(1);
    $this->assertNotNull($order);
    $this->assertSame('2026-12-01', (string) StoredPromises::forOrder($order)?->getShipDate());
    $this->assertSession()->pageTextContains('The delivery estimate changed while your order was being placed: it now ships on Tue 1 Dec 2026 and arrives between Thu 3 Dec 2026 and Mon 7 Dec 2026.');
  }

  /**
   * An order placed under the promise it was shown gets no such message.
   *
   * Checkout's order summary, beside the pane and on the completion page,
   * lists the items without their product page countdowns.
   */
  public function testPromiseKept(): void {
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $this->drupalGet($this->productUrl($tee));
    $this->submitForm([], 'Add to cart');
    $this->drupalGet('cart');
    $this->submitForm([], 'Checkout');
    $this->submitForm([], 'Continue as Guest');
    $this->submitForm([
      'contact_information[email]' => 'guest@example.test',
      'contact_information[email_confirm]' => 'guest@example.test',
    ], 'Continue to review');
    // The pane promises the order; the order summary beside it does not
    // add a product page's promise for each item, for a quantity of one.
    $this->assertSession()->elementsCount('css', '[data-delivery-promise]', 1);
    $this->assertSession()->elementExists('css', '[data-drupal-selector="edit-commerce-delivery-promise"] [data-delivery-promise]');
    $this->submitForm([], 'Pay and complete purchase');
    $this->assertSession()->pageTextContains('Pay the courier.');
    // A placed order is not counted down to a cutoff it no longer needs.
    $this->assertSession()->elementNotExists('css', '[data-delivery-promise]');
    $order = Order::load(1);
    $this->assertNotNull($order);
    $this->assertSame('2026-11-30', (string) StoredPromises::forOrder($order)?->getShipDate());
    $this->assertSession()->pageTextNotContains('The delivery estimate changed');
    $this->assertNull($order->getData('commerce_delivery_promise_shown'));
  }

}
