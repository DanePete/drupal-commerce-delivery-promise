<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\Plugin\Commerce\EntityTrait\LeadTime;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that uninstalling removes everything the module added.
 */
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class UninstallTest extends DeliveryPromiseKernelTestBase {

  /**
   * Fields, trait, display components, policies and the order table go.
   */
  public function testUninstall(): void {
    $this->installSchema('user', ['users_data']);
    $this->installLeadTimeTrait();
    $this->createVariation('ACME-TEE', [$this->store], [LeadTime::LEAD_FIELD => 2]);
    $display = EntityViewDisplay::load('commerce_product_variation.default.default') ?? EntityViewDisplay::create([
      'targetEntityType' => 'commerce_product_variation',
      'bundle' => 'default',
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $display->setComponent('delivery_promise', ['weight' => 3])->save();
    $this->createPolicy();
    $schema = \Drupal::database()->schema();
    $this->assertTrue($schema->tableExists('commerce_order__delivery_promise'));
    $this->assertNotNull(FieldStorageConfig::loadByName('commerce_product_variation', LeadTime::LEAD_FIELD));

    $this->container->get('module_installer')->uninstall(['commerce_delivery_promise']);

    $this->assertFalse($schema->tableExists('commerce_order__delivery_promise'));
    $this->assertNull(FieldStorageConfig::loadByName('commerce_product_variation', LeadTime::LEAD_FIELD));
    $this->assertNull(FieldStorageConfig::loadByName('commerce_product_variation', LeadTime::BACKORDER_FIELD));
    $this->assertSame([], $this->loadVariationType()->getTraits());
    $raw = $this->config('core.entity_view_display.commerce_product_variation.default.default')->getRawData();
    $this->assertArrayNotHasKey('delivery_promise', $raw['content'] ?? []);
    $this->assertArrayNotHasKey('delivery_promise', $raw['hidden'] ?? []);
    $this->assertSame([], \Drupal::configFactory()->listAll('commerce_delivery_promise.'));
    // The calendars belong to Business Calendar and stay.
    $this->assertSame('acme', $this->loadCalendar()->id());

    // And it installs again.
    $this->container->get('module_installer')->install(['commerce_delivery_promise']);
    $this->assertTrue(\Drupal::database()->schema()->tableExists('commerce_order__delivery_promise'));
  }

}
