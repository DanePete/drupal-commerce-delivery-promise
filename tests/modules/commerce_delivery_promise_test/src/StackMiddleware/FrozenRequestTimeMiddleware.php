<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise_test\StackMiddleware;

use Drupal\commerce_delivery_promise_test\FrozenTime;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Gives each request the time a test stopped the clock at.
 *
 * FrozenTime stops the datetime.time service, which the cache backends use
 * to decide whether an item has expired. The internal page cache and the
 * render cache work out when an item expires from the request's own
 * REQUEST_TIME instead. Left at the real time, a clock stopped in the past
 * makes every cached item outlive its max-age, and the tests pass or fail
 * depending on the date they are run.
 */
final class FrozenRequestTimeMiddleware implements HttpKernelInterface {

  /**
   * Constructs the middleware.
   *
   * @param \Symfony\Component\HttpKernel\HttpKernelInterface $httpKernel
   *   The wrapped kernel.
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $keyValue
   *   Holds the frozen time.
   */
  public function __construct(
    protected HttpKernelInterface $httpKernel,
    protected KeyValueFactoryInterface $keyValue,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    $now = $this->keyValue->get(FrozenTime::COLLECTION)->get('now');
    if (is_int($now)) {
      $request->server->set('REQUEST_TIME', $now);
      $request->server->set('REQUEST_TIME_FLOAT', (float) $now);
    }
    return $this->httpKernel->handle($request, $type, $catch);
  }

}
