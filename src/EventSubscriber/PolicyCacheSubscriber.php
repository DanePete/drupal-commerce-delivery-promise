<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\EventSubscriber;

use Drupal\commerce_delivery_promise\DeliveryPromiseCalculator;
use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Config\ConfigRenameEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Makes the calculator forget its policies when one is saved or deleted.
 *
 * The calculator sorts the policies once per request; a request that saves
 * one (a form, a deploy's config import, a queue worker) must not go on
 * promising with the old list.
 */
final class PolicyCacheSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface $calculator
   *   The calculator.
   */
  public function __construct(
    protected DeliveryPromiseCalculatorInterface $calculator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      ConfigEvents::SAVE => 'onChange',
      ConfigEvents::DELETE => 'onChange',
      ConfigEvents::RENAME => 'onChange',
    ];
  }

  /**
   * Resets the calculator's policy list when a policy changes.
   */
  public function onChange(ConfigCrudEvent|ConfigRenameEvent $event): void {
    $names = [$event->getConfig()->getName()];
    if ($event instanceof ConfigRenameEvent) {
      $names[] = $event->getOldName();
    }
    foreach ($names as $name) {
      if (str_starts_with($name, 'commerce_delivery_promise.policy.') && $this->calculator instanceof DeliveryPromiseCalculator) {
        $this->calculator->resetPolicies();
        return;
      }
    }
  }

}
