<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Functional;

use Drupal\commerce_delivery_promise\Form\PromisePolicyForm;
use Drupal\commerce_delivery_promise\PromisePolicyListBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the policy screens: access, the form, the preview, help and status.
 */
#[CoversClass(PromisePolicyForm::class)]
#[CoversClass(PromisePolicyListBuilder::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class PolicyAdminTest extends DeliveryPromiseBrowserTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['help'];

  /**
   * Every route refuses anonymous and unprivileged users.
   */
  public function testAccess(): void {
    $this->createPolicy();
    $paths = [
      'admin/commerce/config/store/delivery-promises',
      'admin/commerce/config/store/delivery-promises/add',
      'admin/commerce/config/store/delivery-promises/acme',
      'admin/commerce/config/store/delivery-promises/acme/delete',
    ];
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'administer business calendars']));
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }
    $this->drupalLogin($this->drupalCreateUser(['administer commerce delivery promise', 'access administration pages']));
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }
    $this->drupalGet('admin/commerce/config/store/delivery-promises/missing');
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Adding, previewing, editing and deleting a policy.
   */
  public function testForm(): void {
    $this->drupalPlaceBlock('local_actions_block');
    $this->drupalLogin($this->drupalCreateUser([
      'administer commerce delivery promise',
      'access administration pages',
      'administer business calendars',
      'access help pages',
      'administer site configuration',
    ]));
    $this->drupalGet('admin/commerce/config/store/delivery-promises');
    $this->assertSession()->pageTextContains('There are no delivery promise policies yet');
    $this->clickLink('Add delivery promise policy');

    // Mistakes are caught on the field they concern.
    $edit = [
      'label' => 'Acme warehouse',
      'id' => 'acme',
      'calendar' => 'acme',
      'cutoff' => '2pm',
      'handling_days' => '0',
      'transit[min]' => '2',
      'transit[max]' => '',
    ];
    $this->submitForm($edit, 'Save');
    $this->assertSession()->pageTextContains('Enter the cutoff as a 24-hour time between 00:00 and 24:00, such as 14:00.');
    $this->assertSession()->pageTextContains('Give both the fewest and the most days in transit, or neither.');
    $this->assertSession()->elementAttributeContains('css', 'input[name="cutoff"]', 'aria-invalid', 'true');

    // The preview uses what has been typed, before saving: Saturday morning
    // waits for Monday.
    $edit['cutoff'] = '14:00';
    $edit['transit[max]'] = '4';
    $edit['preview[date]'] = '2026-11-28';
    $edit['preview[time]'] = '09:30';
    $this->submitForm($edit, 'Update preview');
    $this->assertSession()->pageTextContains('Order by 14:00 CST on Mon 30 Nov to ship the same day. Arrives Wed 2 Dec – Fri 4 Dec.');
    $this->assertSession()->elementTextContains('css', '.delivery-promise-preview__table tbody tr:first-child', 'Mon 30 Nov 14:00 CST');
    $this->assertSession()->elementTextContains('css', '.delivery-promise-preview__table tbody tr:first-child', 'Wed 2 Dec – Fri 4 Dec');
    $this->assertFalse($this->policyExists(), 'The preview saved nothing.');

    // Wrong preview input says so.
    $edit['preview[time]'] = '9.30';
    $this->submitForm($edit, 'Update preview');
    $this->assertSession()->pageTextContains('Enter an order date and a 24-hour time such as 13:30.');
    $edit['preview[time]'] = '09:30';

    $this->submitForm($edit, 'Save');
    $this->assertSession()->pageTextContains('Created the Acme warehouse delivery promise policy.');
    $this->assertSession()->elementTextContains('css', 'table', 'Every store');
    $this->assertSession()->elementTextContains('css', 'table', 'Acme acme, 14:00');
    $policy = $this->loadPolicy();
    $this->assertSame(['calendar' => NULL, 'min' => 2, 'max' => 4], $policy->getTransit());
    $this->assertSame([], $policy->getStoreUuids());
    $this->assertNull($policy->getBackorderDays());

    // Editing: limited to the store, with a backorder time.
    $this->drupalGet($policy->toUrl('edit-form'));
    $this->assertSession()->fieldDisabled('id');
    $this->submitForm([
      'store_mode' => 'selected',
      'stores[' . $this->store->id() . ']' => TRUE,
      'backorder_days' => '5',
      'display[date_format]' => 'l j F',
    ], 'Save');
    $this->assertSession()->pageTextContains('Saved the Acme warehouse delivery promise policy.');
    $policy = $this->loadPolicy();
    $this->assertSame([$this->store->uuid()], $policy->getStoreUuids());
    $this->assertSame(5, $policy->getBackorderDays());
    $this->assertSame('l j F', $policy->getDisplaySetting('date_format'));
    $this->assertSession()->elementTextContains('css', 'table', 'Acme Outfitters');

    // Selected stores but none ticked is refused.
    $this->drupalGet($policy->toUrl('edit-form'));
    $this->submitForm(['stores[' . $this->store->id() . ']' => FALSE], 'Save');
    $this->assertSession()->pageTextContains('Select at least one store, or apply the policy to every store.');

    // Help and the status report.
    $this->drupalGet('admin/help/commerce_delivery_promise');
    $this->assertSession()->pageTextContains('Commerce Delivery Promise tells shoppers when an order ships and when it arrives');
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Delivery promises');
    $this->assertSession()->pageTextContains('1 enabled policy');

    // Deleting.
    $this->drupalGet($policy->toUrl('delete-form'));
    $this->submitForm([], 'Delete');
    $this->assertSession()->pageTextContains('There are no delivery promise policies yet');
  }

  /**
   * Labels and names are escaped everywhere they are shown.
   */
  public function testEscaping(): void {
    $this->createPolicy(['label' => '<script>alert("acme")</script>']);
    $this->drupalLogin($this->drupalCreateUser(['administer commerce delivery promise', 'access administration pages']));
    $this->drupalGet('admin/commerce/config/store/delivery-promises');
    $this->assertSession()->responseNotContains('<script>alert("acme")</script>');
    $this->assertSession()->assertEscaped('<script>alert("acme")</script>');
  }

}
