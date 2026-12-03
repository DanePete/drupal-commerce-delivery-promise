<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\EventSubscriber;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\commerce_delivery_promise\StackMiddleware\SharedCacheLifetimeMiddleware;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Session\SessionConfigurationInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Expires a cached anonymous page before its promise data runs out.
 *
 * Drupal's internal page cache ignores max-age and keeps an anonymous page
 * until a cache tag is invalidated, which for a product page can be weeks.
 * The countdown script moves from one deadline to the next on its own, but
 * a page only carries so many of them (the policy's horizon). The page
 * cache does honor an Expires header, so for a page that may be cached
 * this sets Expires to the last deadline the page's promises know. Until
 * then the cached page is served and stays right; after it, the next
 * visitor gets a fresh page with fresh deadlines.
 *
 * HTTP/1.1 caches and browsers give Cache-Control precedence over Expires,
 * so they are bounded separately, by SharedCacheLifetimeMiddleware, which
 * caps max-age, s-maxage and Surrogate-Control at the same instant. Pages
 * for visitors with a session (which the page cache never stores) are left
 * alone.
 */
final class PageCacheExpirySubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\Core\Session\SessionConfigurationInterface $sessionConfiguration
   *   Tells requests with a session apart.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Supplies the request time.
   * @param \Drupal\Core\PageCache\ResponsePolicy\KillSwitch $killSwitch
   *   Keeps the page cache from storing a page whose promise must not be
   *   kept.
   */
  public function __construct(
    protected SessionConfigurationInterface $sessionConfiguration,
    protected TimeInterface $time,
    #[Autowire(service: 'page_cache_kill_switch')]
    protected KillSwitch $killSwitch,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After HtmlResponseSubscriber has rendered placeholders and merged
    // their attachments, and after FinishResponseSubscriber has set its
    // default Expires header.
    return [KernelEvents::RESPONSE => ['onResponse', -100]];
  }

  /**
   * Sets Expires from the promises on the page.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    $response = $event->getResponse();
    if (!$response instanceof HtmlResponse || $this->sessionConfiguration->hasSession($event->getRequest())) {
      return;
    }
    $expires = $response->getAttachments()['drupalSettings']['commerceDeliveryPromise']['expires'] ?? NULL;
    if (!is_array($expires) || $expires === []) {
      return;
    }
    $now = $this->time->getRequestTime();
    $earliest = min(array_map('intval', $expires));
    if ($earliest <= $now) {
      // A promise that holds for this request only (a subscriber's max-age
      // of 0) or no longer holds at all. The page cache would keep an
      // Expires in the past for good, so it must not store the page, and
      // shared caches get no lifetime either.
      $this->killSwitch->trigger();
      $response->headers->set(SharedCacheLifetimeMiddleware::HEADER, (string) $now);
      return;
    }
    $current = $response->getExpires();
    if ($current !== NULL && $current->getTimestamp() > $now && $current->getTimestamp() <= $earliest) {
      // Something else already wants the page gone sooner.
      $earliest = $current->getTimestamp();
    }
    else {
      $response->setExpires(new \DateTimeImmutable('@' . $earliest));
    }
    // Tells SharedCacheLifetimeMiddleware, which runs outside the page
    // cache and so sees cached responses too, until when to let proxies and
    // CDNs keep the page.
    $response->headers->set(SharedCacheLifetimeMiddleware::HEADER, (string) $earliest);
  }

}
