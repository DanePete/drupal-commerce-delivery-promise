<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Functional;

use Drupal\commerce_delivery_promise\EventSubscriber\PageCacheExpirySubscriber;
use Drupal\commerce_delivery_promise\Hook\DeliveryPromiseHooks;
use Drupal\commerce_delivery_promise\Render\LazyBuilders;
use Drupal\commerce_delivery_promise_test\EventSubscriber\CdnHeadersSubscriber;
use Drupal\commerce_delivery_promise_test\EventSubscriber\WarehouseSubscriber;
use Drupal\Component\Serialization\Json;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the promise on product pages, and how every cache treats it.
 */
#[CoversClass(DeliveryPromiseHooks::class)]
#[CoversClass(LazyBuilders::class)]
#[CoversClass(PageCacheExpirySubscriber::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class ProductPageTest extends DeliveryPromiseBrowserTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['page_cache', 'dynamic_page_cache'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setContainerParameter('http.response.debug_cacheability_headers', TRUE);
    $this->rebuildContainer();
    $this->resetAll();
  }

  /**
   * Returns the decoded data attribute of the promise on the page.
   *
   * @return array<string, mixed>
   *   The payload.
   */
  private function payload(): array {
    $element = $this->assertSession()->elementExists('css', '[data-delivery-promise]');
    $payload = Json::decode((string) $element->getAttribute('data-delivery-promise'));
    $this->assertIsArray($payload);
    return $payload;
  }

  /**
   * Anonymous pages: page-cached until the last deadline they carry.
   */
  public function testAnonymousPageCache(): void {
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $url = $product?->toUrl();
    $this->assertNotNull($url);

    // Without a policy there is nothing to promise.
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementNotExists('css', '[data-delivery-promise]');
    $this->createPolicy();

    // Creating the policy invalidated the cached page.
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-ship]', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-arrival]', 'Arrives Wed 2 Dec – Fri 4 Dec.');
    $payload = $this->payload();
    $this->assertSame($this->at('2026-11-30 10:00')->getTimestamp(), $payload['generated']);
    $last = $payload['segments'][count($payload['segments']) - 1][0];
    $this->assertSame($this->at('2026-12-14 14:00')->getTimestamp(), $last);
    // The promise's own max-age (the cutoff) is checked in RenderingTest;
    // the page's is Commerce's add to cart form's, 0, which the internal
    // page cache ignores like any other. What it does honor is Expires:
    // keep the page only while its deadlines last.
    $this->assertSame(gmdate('D, d M Y H:i:s', $last) . ' GMT', $this->getSession()->getResponseHeader('Expires'));
    $this->assertSession()->responseContains('commerce_delivery_promise/js/delivery-promise.js');

    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');

    // A day later the internal page cache, which ignores max-age, still
    // serves Monday's HTML: the countdown script moves it on (see
    // CountdownTest), and the sentence stays true.
    $this->freeze('2026-12-01 10:00');
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertSame($this->at('2026-11-30 10:00')->getTimestamp(), $this->payload()['generated']);

    // Once its last deadline has passed, the page cache lets the page go.
    $this->freeze('2026-12-14 15:00');
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-ship]', 'Order by 14:00 CST on Tue 15 Dec to ship the same day.');
  }

  /**
   * Proxies and CDNs never keep the page longer than its deadlines last.
   *
   * Sites that purge by cache tag often let them keep pages for a year;
   * nothing purges a page whose deadlines have simply run out.
   */
  public function testSharedCacheLifetime(): void {
    $this->config('system.performance')->set('cache.page.max_age', 31536000)->save();
    $this->createPolicy();
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $url = $product?->toUrl();
    $this->assertNotNull($url);
    $last = $this->at('2026-12-14 14:00')->getTimestamp();

    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSame($last - $this->at('2026-11-30 10:00')->getTimestamp(), $this->directive('Cache-Control', 'max-age'));
    $this->assertStringContainsString('public', (string) $this->getSession()->getResponseHeader('Cache-Control'));

    // Served by the internal page cache a day later: a day less is left.
    $this->freeze('2026-12-01 10:00');
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertSame($last - $this->at('2026-12-01 10:00')->getTimestamp(), $this->directive('Cache-Control', 'max-age'));

    // A CDN module's own shared lifetimes are capped too; shorter ones stay.
    \Drupal::state()->set(CdnHeadersSubscriber::STATE, TRUE);
    $cdn_url = clone $url;
    $cdn_url->setOption('query', ['cdn' => 1]);
    $this->drupalGet($cdn_url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSame(60, $this->directive('Cache-Control', 'max-age'));
    // Built a day later, the page carries deadlines a day further on.
    $left = $this->at('2026-12-15 14:00')->getTimestamp() - $this->at('2026-12-01 10:00')->getTimestamp();
    $this->assertSame($left, $this->directive('Cache-Control', 's-maxage'));
    $this->assertSame($left, $this->directive('Surrogate-Control', 'max-age'));

    // Pages without promises keep the site's lifetime.
    \Drupal::state()->set(CdnHeadersSubscriber::STATE, FALSE);
    $this->drupalGet('user/login');
    $this->assertSame(31536000, $this->directive('Cache-Control', 'max-age'));
  }

  /**
   * Returns a numeric directive of a response header, or NULL.
   */
  private function directive(string $header, string $name): ?int {
    $value = (string) $this->getSession()->getResponseHeader($header);
    return preg_match('/(?:^|[,\s])' . preg_quote($name, '/') . '=(\d+)/', $value, $match) ? (int) $match[1] : NULL;
  }

  /**
   * Signed-in pages: the dynamic page cache keeps the page, the promise renews.
   */
  public function testDynamicPageCache(): void {
    $this->createPolicy();
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $url = $product?->toUrl();
    $this->assertNotNull($url);
    $this->drupalLogin($this->drupalCreateUser(['view commerce_product']));

    $this->drupalGet($url);
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-ship]', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');
    // A signed-in page is private; it gets no Expires of the module's.
    $this->assertNotSame(gmdate('D, d M Y H:i:s', $this->at('2026-12-14 14:00')->getTimestamp()) . ' GMT', $this->getSession()->getResponseHeader('Expires'));

    // After the cutoff the page still comes from the dynamic page cache, but
    // the promise, a placeholder with its own max-age, is rebuilt.
    $this->freeze('2026-11-30 14:00');
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-ship]', 'Order by 14:00 CST on Tue 1 Dec to ship the same day.');
  }

  /**
   * A promise withheld for a moment is not left off cached pages for good.
   *
   * A subscriber that fails, as an ERP client does while the ERP is down,
   * withholds the promise for a minute. The internal page cache ignores
   * max-age, so the page has to say when it expires.
   */
  public function testWithheldBriefly(): void {
    $this->createPolicy();
    $url = $this->createVariation('ACME-TEE', [$this->store])->getProduct()?->toUrl();
    $this->assertNotNull($url);
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['fail' => TRUE]);
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementNotExists('css', '[data-delivery-promise]');

    // The ERP is back; a minute later the page is built again.
    \Drupal::state()->set(WarehouseSubscriber::STATE, []);
    $this->freeze('2026-11-30 10:01:01');
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-ship]', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');
  }

  /**
   * A promise a subscriber says must not be cached is not page-cached.
   *
   * A live stock lookup answers with max-age 0: nothing invalidates it when
   * the answer changes. The internal page cache ignores max-age, so without
   * more the first visitor's answer would be served for the policy's whole
   * horizon, or, when the promise was withheld, until something unrelated
   * cleared the page.
   */
  public function testUncacheableInputs(): void {
    $this->config('system.performance')->set('cache.page.max_age', 31536000)->save();
    $this->createPolicy();
    $url = $this->createVariation('ACME-TEE', [$this->store])->getProduct()?->toUrl();
    $this->assertNotNull($url);
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['max_age' => 0]);
    $this->drupalGet($url);
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-ship]', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');
    $this->assertSame(0, $this->directive('Cache-Control', 'max-age'));

    // The live answer changes, and nothing is invalidated.
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['max_age' => 0, 'warehouses' => ['ACME-' => ['handling' => 1]]]);
    $this->drupalGet($url);
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-ship]', 'Order by 14:00 CST on Mon 30 Nov to ship on Tue 1 Dec.');

    // Withheld for now, with an answer that must not be cached either.
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['max_age' => 0, 'withhold' => ['ACME-TEE']]);
    $this->drupalGet($url);
    $this->assertSession()->elementNotExists('css', '[data-delivery-promise]');
    \Drupal::state()->set(WarehouseSubscriber::STATE, ['max_age' => 0]);
    $this->drupalGet($url);
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-ship]', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');
  }

  /**
   * The promise follows saved changes to the calendar at once.
   */
  public function testCalendarChange(): void {
    $this->createPolicy();
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $url = $product?->toUrl();
    $this->assertNotNull($url);
    $this->drupalGet($url);
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');

    $calendar = $this->loadCalendar();
    $this->addDay($calendar, '2026-11-30');
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSession()->elementTextEquals('css', '[data-delivery-promise-ship]', 'Order by 14:00 CST on Tue 1 Dec to ship the same day.');
  }

}
