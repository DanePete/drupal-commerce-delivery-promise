<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\StackMiddleware;

use Drupal\Component\Datetime\TimeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Keeps proxies and CDNs from holding a page longer than its promises last.
 *
 * A page that carries delivery promises knows deadlines for only so many
 * days, and PageCacheExpirySubscriber tells Drupal's own page cache when to
 * let it go. Shared caches take their lifetime from Cache-Control, which
 * takes precedence over Expires, and sites that purge by cache tag often
 * set that to a year, because a purge keeps pages fresh. Time passing
 * invalidates no tag, so such a page would sit at the edge, showing no
 * promise, until something unrelated purged it.
 *
 * This runs outside the page cache, so it sees every response, cached or
 * not, and shortens max-age, s-maxage and Surrogate-Control to what is left
 * until the page's last deadline. Shorter lifetimes stay as they are.
 */
final class SharedCacheLifetimeMiddleware implements HttpKernelInterface {

  /**
   * The response header that carries the time the page's promises run out.
   *
   * A Unix timestamp, set by PageCacheExpirySubscriber only on pages that
   * carry promises, so nothing else is touched.
   */
  public const HEADER = 'X-Delivery-Promise-Expires';

  /**
   * Constructs the middleware.
   *
   * @param \Symfony\Component\HttpKernel\HttpKernelInterface $httpKernel
   *   The wrapped kernel.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Supplies the request time.
   */
  public function __construct(
    protected HttpKernelInterface $httpKernel,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    $response = $this->httpKernel->handle($request, $type, $catch);
    if ($type !== self::MAIN_REQUEST) {
      return $response;
    }
    $until = $response->headers->get(self::HEADER);
    if ($until === NULL || !ctype_digit($until)) {
      return $response;
    }
    $remaining = max(0, (int) $until - $this->time->getRequestTime());
    foreach (['max-age', 's-maxage'] as $directive) {
      if ($response->headers->hasCacheControlDirective($directive) && (int) $response->headers->getCacheControlDirective($directive) > $remaining) {
        $response->headers->addCacheControlDirective($directive, (string) $remaining);
      }
    }
    // Fastly-style CDNs read their own header first.
    foreach (['Surrogate-Control', 'CDN-Cache-Control', 'Cloudflare-CDN-Cache-Control'] as $name) {
      $value = $response->headers->get($name);
      if ($value !== NULL) {
        $response->headers->set($name, (string) preg_replace_callback('/\b(s-maxage|max-age)=(\d+)/i', static fn (array $m): string => $m[1] . '=' . min((int) $m[2], $remaining), $value));
      }
    }
    return $response;
  }

}
