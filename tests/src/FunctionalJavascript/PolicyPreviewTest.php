<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\FunctionalJavascript;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the live preview on the policy form.
 */
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class PolicyPreviewTest extends DeliveryPromiseWebDriverTestBase {

  /**
   * The preview follows unsaved settings, by mouse and by keyboard.
   */
  public function testPreview(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer commerce delivery promise', 'access administration pages']));
    $this->drupalGet('admin/commerce/config/store/delivery-promises/add');
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();
    $assert->pageTextContains('The preview appears when the settings above are complete and valid.');

    $page->fillField('Name', 'Acme warehouse');
    // Core fetches the machine name over AJAX as the name is typed; wait for
    // the whole name's, not the first preview, which can be a partial one.
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelector(".machine-name-value") && document.querySelector(".machine-name-value").textContent === "acme_warehouse"'));
    $page->selectFieldOption('Business calendar', 'acme');
    $page->fillField('Order cutoff', '14:00');
    $page->fillField('transit[min]', '2');
    $page->fillField('transit[max]', '4');
    // Typing into a date input follows the browser's locale; set the value
    // as the date picker would.
    $this->getSession()->executeScript("document.querySelector('[name=\"preview[date]\"]').value = '2026-11-30';");
    $page->fillField('preview[time]', '09:30');
    $page->pressButton('Update preview');
    $this->assertNotNull($assert->waitForElement('css', '.delivery-promise-preview__table'));
    $this->assertTrue($assert->waitForText('Order by 14:00 CST on Mon 30 Nov to ship the same day. Arrives Wed 2 Dec – Fri 4 Dec.'));
    $this->assertTrue($this->getSession()->wait(5000, 'document.getElementById("drupal-live-announce") && document.getElementById("drupal-live-announce").textContent.indexOf("Preview updated") !== -1'));

    // A 09:00 cutoff, entered but not saved, is already missed at 09:30;
    // the preview is refreshed from the keyboard.
    $page->fillField('Order cutoff', '09:00');
    $button = $assert->buttonExists('Update preview');
    $button->focus();
    $button->keyPress(13);
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelector("#delivery-promise-preview") && document.querySelector("#delivery-promise-preview").textContent.indexOf("Order by 09:00 CST on Tue 1 Dec") !== -1'));
    // The machine name is generated from the name.
    $this->assertFalse($this->policyExists('acme_warehouse'));

    // Saving after the AJAX requests keeps the values.
    $page->pressButton('Save');
    $this->assertTrue($assert->waitForText('Created the Acme warehouse delivery promise policy.'));
    $this->assertSame('09:00', $this->loadPolicy('acme_warehouse')->getCutoff());
  }

}
