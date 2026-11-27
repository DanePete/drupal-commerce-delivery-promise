<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce\Plugin\Commerce\EntityTrait\EntityTraitInterface;
use Drupal\commerce_order\Entity\OrderType;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\commerce_shipping\Entity\Shipment;
use Drupal\Core\Session\AccountInterface;

/**
 * Base class for kernel tests with Commerce Shipping.
 *
 * Sets up what Commerce Shipping's own kernel base class does, without
 * extending it: a test class whose parent comes from an optional module
 * cannot even be loaded where that module is absent, which stops PHPUnit
 * before it runs any test in the directory. Here the test is skipped with
 * the reason instead.
 */
abstract class ShippingPromiseKernelTestBase extends DeliveryPromiseKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Commerce Shipping and Physical are enabled with the test's modules,
    // before the store exists, as Commerce Shipping's own base class does
    // (enabling them later leaves the store without their fields). Where
    // they are not in the codebase, Drupal 12 until they support Commerce 4,
    // the test is skipped, with the reason.
    if (!class_exists(Shipment::class) || !class_exists('Drupal\physical\Weight')) {
      $this->markTestSkipped('This integration test needs the Commerce Shipping and Physical modules, which are not in the codebase. (Composer cannot install them on Drupal 12 until they have releases that support Commerce 4.)');
    }
    static::$modules = array_merge(static::$modules, [
      'physical',
      'path',
      'commerce_shipping',
      'commerce_shipping_test',
    ]);
    parent::setUp();
    $this->installEntitySchema('commerce_shipping_method');
    $this->installEntitySchema('commerce_shipment');
    $this->installConfig(['user', 'profile', 'commerce_product', 'commerce_order', 'commerce_shipping']);
    $this->grantRolePermissions(AccountInterface::ANONYMOUS_ROLE, ['view commerce_shipping_method']);
    $this->grantRolePermissions(AccountInterface::AUTHENTICATED_ROLE, ['view commerce_shipping_method']);

    $variation_type = ProductVariationType::load('default');
    $this->assertNotNull($variation_type);
    $variation_type->setGenerateTitle(FALSE)->save();
    $trait_manager = $this->container->get('plugin.manager.commerce_entity_trait');
    $trait = $trait_manager->createInstance('purchasable_entity_shippable');
    $this->assertInstanceOf(EntityTraitInterface::class, $trait);
    $trait_manager->installTrait($trait, 'commerce_product_variation', 'default');

    $order_type = OrderType::load('default');
    $this->assertNotNull($order_type);
    $order_type->setThirdPartySetting('commerce_shipping', 'shipment_type', 'default')->save();
    $this->container->get('commerce.configurable_field_manager')->createField(Shipment::buildShipmentsFieldDefinition((string) $order_type->id()));
  }

}
