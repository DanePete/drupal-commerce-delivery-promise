<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise_test\EventSubscriber;

use Drupal\Core\State\StateInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sets long shared-cache lifetimes, as a CDN integration module does.
 */
final class CdnHeadersSubscriber implements EventSubscriberInterface {

  /**
   * The state key that switches it on.
   */
  public const STATE = 'commerce_delivery_promise_test.cdn_headers';

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   Says whether to set the headers.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After core's FinishResponseSubscriber, where CDN modules add theirs.
    return [KernelEvents::RESPONSE => ['onResponse', -50]];
  }

  /**
   * Keeps the response at the edge for a year.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$this->state->get(self::STATE)) {
      return;
    }
    $headers = $event->getResponse()->headers;
    $headers->set('Cache-Control', 'public, max-age=60, s-maxage=31536000');
    $headers->set('Surrogate-Control', 'max-age=31536000');
  }

}
