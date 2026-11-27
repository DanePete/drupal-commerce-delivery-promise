<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\EventSubscriber;

use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\commerce_delivery_promise\Render\PromiseRenderer;
use Drupal\commerce_shipping\Event\ShippingEvents;
use Drupal\commerce_shipping\Event\ShippingRatesEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds a delivery estimate to each shipping option in checkout.
 *
 * Registered only when Commerce Shipping is installed. Commerce Shipping
 * dispatches its rates event once per shipping method, so every rate of the
 * method shares the estimate: "Arrives Wed 2 Dec – Fri 4 Dec." under
 * "Standard: $5.00" and an earlier window under "Express". The text is
 * appended to the rate's description, which the rate widget prints as
 * escaped plain text, whatever shipping method plugin produced the rate.
 */
final class ShippingRatesSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface $calculator
   *   Calculates each method's promise for the shipment.
   * @param \Drupal\commerce_delivery_promise\Render\PromiseRenderer $renderer
   *   Formats the estimate.
   */
  public function __construct(
    protected DeliveryPromiseCalculatorInterface $calculator,
    protected PromiseRenderer $renderer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Late, after carriers and promotions have settled the rates.
    return [ShippingEvents::SHIPPING_RATES => ['onRates', -100]];
  }

  /**
   * Appends the estimate to every rate of the method.
   */
  public function onRates(ShippingRatesEvent $event): void {
    $rates = $event->getRates();
    if ($rates === []) {
      return;
    }
    $result = $this->calculator->forShipment($event->getShipment(), NULL, $event->getShippingMethod());
    $timeline = $result->getTimeline();
    $policy = $result->policy;
    if ($timeline === NULL || $policy === NULL || !$policy->getDisplaySetting('rate_estimates')) {
      return;
    }
    $segment = $timeline->current();
    $format = (string) $policy->getDisplaySetting('date_format');
    // Plain text: the rate widget escapes the description itself.
    $estimate = $this->renderer->arrivalPlain($segment, $format)
      ?? $this->renderer->shipPlain($segment->shipDate, $format);
    foreach ($rates as $rate) {
      $description = trim($rate->getDescription());
      $rate->setDescription($description === '' ? $estimate : $description . ' ' . $estimate);
    }
    $event->setRates($rates);
  }

}
