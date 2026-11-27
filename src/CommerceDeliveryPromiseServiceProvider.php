<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise;

use Drupal\commerce_delivery_promise\EventSubscriber\ShippingRatesSubscriber;
use Drupal\commerce_delivery_promise\EventSubscriber\StockSubscriber;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;

/**
 * Registers the Commerce Stock and Commerce Shipping integrations.
 *
 * Both modules are optional. Their subscribers name those modules' classes
 * and services, so they exist in the container only when the module does;
 * without it the promise is calculated with nothing backordered and with
 * the policy's default transit time.
 */
class CommerceDeliveryPromiseServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    $modules = $container->getParameter('container.modules');
    if (!is_array($modules)) {
      return;
    }
    if (isset($modules['commerce_stock'])) {
      $container->register('commerce_delivery_promise.stock_subscriber', StockSubscriber::class)
        ->setAutowired(TRUE)
        ->addTag('event_subscriber');
    }
    if (isset($modules['commerce_shipping'])) {
      $container->register('commerce_delivery_promise.shipping_rates_subscriber', ShippingRatesSubscriber::class)
        ->setAutowired(TRUE)
        ->addTag('event_subscriber');
    }
  }

}
