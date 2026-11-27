<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\FunctionalJavascript;

use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\commerce_order\Entity\Order;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drives the forms and the visitor's flow the way a person does.
 *
 * Type, then press the button at once: no test here waits for an AJAX
 * request between its last edit and the button. Core disables an element
 * that starts an AJAX request until the response arrives, and a disabled
 * field is left out of the submission, so a field that carried #ajax would
 * lose the value typed last. The promise policy form has #ajax only on a
 * button, and these tests keep it that way.
 */
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class PersonPaceTest extends DeliveryPromiseWebDriverTestBase {

  /**
   * Loads a policy as the web request saved it, not from this process's cache.
   */
  private function freshPolicy(string $id = 'acme'): PromisePolicyInterface {
    \Drupal::entityTypeManager()->getStorage('commerce_delivery_promise_policy')->resetCache();
    \Drupal::configFactory()->reset();
    return $this->loadPolicy($id);
  }

  /**
   * Adding a policy: every field filled, Save pressed straight after.
   */
  public function testAddPolicyAtOnce(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer commerce delivery promise', 'access administration pages']));
    $this->drupalGet('admin/commerce/config/store/delivery-promises/add');
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();

    $page->fillField('Name', 'Acme warehouse');
    $this->assertNotNull($assert->waitForElementVisible('css', '.machine-name-value'));
    $page->selectFieldOption('Business calendar', 'acme');
    $page->fillField('Order cutoff', '15:30');
    // The display settings sit in a closed section, opened as a person would.
    $this->getSession()->executeScript("document.querySelectorAll('details').forEach((details) => { details.open = true; });");
    $page->fillField('handling_days', '1');
    $page->fillField('transit[min]', '2');
    $page->fillField('transit[max]', '5');
    $page->fillField('display[countdown_hours]', '6');
    $page->fillField('display[date_format]', 'l j F');
    $page->fillField('display[time_format]', 'H:i');
    // The value typed last, and Save at once.
    $page->fillField('display[stored_date_format]', 'j F Y');
    $page->pressButton('Save');

    $this->assertTrue($assert->waitForText('Created the Acme warehouse delivery promise policy.'));
    $policy = $this->freshPolicy('acme_warehouse');
    $this->assertSame('15:30', $policy->getCutoff());
    $this->assertSame(1, $policy->getHandlingDays());
    $this->assertSame(['calendar' => NULL, 'min' => 2, 'max' => 5], $policy->getTransit());
    $this->assertSame(6, $policy->getDisplaySetting('countdown_hours'));
    $this->assertSame('l j F', $policy->getDisplaySetting('date_format'));
    $this->assertSame('H:i', $policy->getDisplaySetting('time_format'));
    $this->assertSame('j F Y', $policy->getDisplaySetting('stored_date_format'));
  }

  /**
   * Editing: a changed field is saved when Save follows it at once.
   *
   * Also the error path: a refused value is reported, and the corrected one
   * saved, each time pressing Save straight after typing.
   */
  public function testEditPolicyAtOnce(): void {
    $this->createPolicy();
    $this->drupalLogin($this->drupalCreateUser(['administer commerce delivery promise', 'access administration pages']));
    $this->drupalGet('admin/commerce/config/store/delivery-promises/acme');
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();

    $page->fillField('Order cutoff', '25:00');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Enter the cutoff as a 24-hour time between 00:00 and 24:00'));
    $this->assertSame('14:00', $this->freshPolicy()->getCutoff());

    $page->fillField('Order cutoff', '16:45');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the Acme warehouse delivery promise policy.'));
    $this->assertSame('16:45', $this->freshPolicy()->getCutoff());

    // Limiting to a store, ticking its box and saving at once.
    $this->drupalGet('admin/commerce/config/store/delivery-promises/acme');
    $page->selectFieldOption('store_mode', 'selected');
    $page->checkField('stores[' . $this->store->id() . ']');
    $page->fillField('backorder_days', '4');
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Saved the Acme warehouse delivery promise policy.'));
    $policy = $this->freshPolicy();
    $this->assertSame([$this->store->uuid()], $policy->getStoreUuids());
    $this->assertSame(4, $policy->getBackorderDays());
  }

  /**
   * A shopper adds a product, checks out and places the order.
   *
   * Every step is pressed as soon as its fields are filled.
   */
  public function testShopperAtOnce(): void {
    $this->createPolicy();
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();

    $this->drupalGet((string) $product?->toUrl()->toString());
    $this->setBrowserClock('2026-11-30 10:00');
    $this->assertTrue($assert->waitForText('Order within 4 hours to ship today.'));
    $page->pressButton('Add to cart');
    $this->assertTrue($assert->waitForText('added to'));

    $this->drupalGet('cart');
    $this->assertNotNull($assert->waitForElement('css', '.delivery-promise-summary'));
    $page->pressButton('Checkout');
    $this->assertNotNull($assert->waitForButton('Continue as Guest'));
    $page->pressButton('Continue as Guest');

    $this->assertTrue($assert->waitForText('Contact information'));
    $page->fillField('contact_information[email]', 'guest@example.test');
    $page->fillField('contact_information[email_confirm]', 'guest@example.test');
    $page->fillField('billing_information[profile][address][0][address][given_name]', 'Northwind');
    $page->fillField('billing_information[profile][address][0][address][family_name]', 'Traders');
    $page->fillField('billing_information[profile][address][0][address][address_line1]', '2 Example Road');
    $page->fillField('billing_information[profile][address][0][address][postal_code]', '53597');
    $page->fillField('billing_information[profile][address][0][address][locality]', 'Springfield');
    $page->fillField('billing_information[profile][address][0][address][administrative_area]', 'WI');
    // The last field is typed, and the button pressed at once.
    $page->pressButton('Continue to review');

    $this->assertNotNull($assert->waitForElement('css', '[data-drupal-selector="edit-commerce-delivery-promise"] [data-delivery-promise]'));
    $this->assertTrue($assert->waitForText('Order within'));
    $page->pressButton('Complete checkout');
    $this->assertTrue($assert->waitForText('Your order number is'));
    $order = Order::load(1);
    $this->assertNotNull($order);
    $this->assertSame('completed', $order->getState()->getId());
  }

}
