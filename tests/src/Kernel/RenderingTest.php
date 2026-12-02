<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\Render\PromiseRenderer;
use Drupal\commerce_delivery_promise_test\EventSubscriber\WarehouseSubscriber;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\HtmlResponse;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests what a promise renders: the cache-safe sentence and the deadlines.
 */
#[CoversClass(PromiseRenderer::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class RenderingTest extends DeliveryPromiseKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'commerce_delivery_promise_test',
    'language',
    'locale',
  ];

  /**
   * Monday 30 November 2026, 10:00 in Chicago.
   */
  private const MONDAY = 1796054400;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location']);
    $this->installConfig(['language', 'locale']);
    $this->createPolicy();
    $this->assertSame(self::MONDAY, $this->at('2026-11-30 10:00')->getTimestamp());
    $this->freezeClock(self::MONDAY);
  }

  /**
   * The element carries a true sentence, the deadlines and a max-age.
   */
  public function testElement(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $renderer = $this->container->get('commerce_delivery_promise.renderer');
    $build = $renderer->build($this->calculator()->forPurchasable($variation, $this->store));

    $this->assertSame('commerce_delivery_promise', $build['#theme']);
    $this->assertSame('Order by 14:00 CST on Mon 30 Nov to ship the same day.', (string) $build['#ship_text']);
    $this->assertSame('Arrives Wed 2 Dec – Fri 4 Dec.', (string) $build['#arrival_text']);
    $this->assertFalse($build['#backordered']);
    // The render and dynamic page caches keep it until the cutoff: through
    // 13:59:59, as cache backends keep an item through its last second.
    $this->assertSame(4 * 3600 - 1, $build['#cache']['max-age']);
    $this->assertContains('config:commerce_delivery_promise.policy.acme', $build['#cache']['tags']);

    $payload = Json::decode($build['#attributes']['data-delivery-promise']);
    $this->assertSame(1, $payload['v']);
    $this->assertSame('America/Chicago', $payload['tz']);
    $this->assertSame(self::MONDAY, $payload['generated']);
    $this->assertSame(12 * 3600, $payload['countdown']);
    $this->assertCount(11, $payload['segments']);
    $this->assertSame([self::MONDAY + 4 * 3600, '2026-11-30', 0, 0], $payload['segments'][0]);
    $this->assertSame([self::MONDAY + 28 * 3600, '2026-12-01', 1, 0], $payload['segments'][1]);
    $this->assertSame('Mon 30 Nov', $payload['ship']['2026-11-30']);
    $this->assertSame('Tue 1 Dec', $payload['ship']['2026-12-01']);
    $this->assertSame('Arrives Wed 2 Dec – Fri 4 Dec.', $payload['arrival'][0]);
    $this->assertSame('Arrives Thu 3 Dec – Mon 7 Dec.', $payload['arrival'][1]);
    // The page cache expires the page when the last deadline passes.
    $last = $payload['segments'][10][0];
    $this->assertSame(['t' . $last => $last], $build['#attached']['drupalSettings']['commerceDeliveryPromise']['expires']);
    $this->assertSame(['commerce_delivery_promise/countdown'], $build['#attached']['library']);

    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('data-delivery-promise="{', $html);
    $this->assertStringContainsString('data-delivery-promise-ship>Order by 14:00 CST on Mon 30 Nov to ship the same day.</p>', $html);
    $this->assertMatchesRegularExpression('/data-delivery-promise-backorder hidden>/', $html);
  }

  /**
   * A page built for each request says so, and is never cached.
   *
   * The countdown script takes the server's time at face value only then.
   */
  public function testFreshPayload(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $renderer = $this->container->get('commerce_delivery_promise.renderer');
    $result = $this->calculator()->forPurchasable($variation, $this->store);

    $build = $renderer->build($result);
    $this->assertArrayNotHasKey('fresh', Json::decode($build['#attributes']['data-delivery-promise']));
    $this->assertSame(4 * 3600 - 1, $build['#cache']['max-age']);

    $build = $renderer->build($result, '', TRUE);
    $payload = Json::decode($build['#attributes']['data-delivery-promise']);
    $this->assertSame(1, $payload['fresh']);
    $this->assertSame(self::MONDAY, $payload['generated']);
    $this->assertSame(0, $build['#cache']['max-age']);

    // A cart's summary and every part of it.
    $cart = $this->createCart($this->store, [
      [$variation, '1'],
      [$this->createVariation('ACME-CAP', [$this->store]), '1'],
    ]);
    $summary = $renderer->buildSummary($this->calculator()->forOrder($cart), TRUE, TRUE);
    $this->assertSame(0, $summary['#cache']['max-age']);
    $this->assertSame(1, Json::decode($summary['#promise']['#attributes']['data-delivery-promise'])['fresh']);
  }

  /**
   * Passed deadlines are dropped; a promise with none left is not shown.
   */
  public function testPassedDeadlines(): void {
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $renderer = $this->container->get('commerce_delivery_promise.renderer');
    // Calculated for Monday, rendered on Tuesday at noon.
    $result = $this->calculator()->forPurchasable($variation, $this->store, '1', $this->at('2026-11-30 10:00'));
    $this->freezeClock(self::MONDAY + 26 * 3600);
    $build = $renderer->build($result);
    $this->assertSame('Order by 14:00 CST on Tue 1 Dec to ship the same day.', (string) $build['#ship_text']);
    $this->assertSame(2 * 3600 - 1, $build['#cache']['max-age']);
    $this->assertCount(10, Json::decode($build['#attributes']['data-delivery-promise'])['segments']);

    // Rendered after every deadline it knows: nothing, and not cached.
    $this->freezeClock(self::MONDAY + 60 * 86400);
    $build = $renderer->build($result);
    $this->assertArrayNotHasKey('#theme', $build);
    $this->assertSame(0, $build['#cache']['max-age']);
  }

  /**
   * Output is escaped, whatever a date format or a label contains.
   */
  public function testEscaping(): void {
    $policy = $this->loadPolicy();
    $display = $policy->get('display');
    $display['date_format'] = '\<\i\m\g \s\r\c\=\x \o\n\e\r\r\o\r\=\a\l\e\r\t\(\1\)\>D';
    $policy->set('display', $display)->save();
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $build = $this->container->get('commerce_delivery_promise.renderer')->build($this->calculator()->forPurchasable($variation, $this->store));
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringNotContainsString('<img', $html);
    $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;Mon', $html);
  }

  /**
   * The countdown script gets plain text, so nothing is escaped twice.
   */
  public function testPlainTextPayload(): void {
    $policy = $this->loadPolicy();
    $display = $policy->get('display');
    $display['date_format'] = 'D & j M';
    $policy->set('display', $display)->save();
    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    $build = $this->container->get('commerce_delivery_promise.renderer')->build($this->calculator()->forPurchasable($variation, $this->store));
    // The script writes these with textContent.
    $payload = Json::decode($build['#attributes']['data-delivery-promise']);
    $this->assertSame('Mon & 30 Nov', $payload['ship']['2026-11-30']);
    $this->assertSame('Arrives Wed & 2 Dec – Fri & 4 Dec.', $payload['arrival'][0]);
    // The HTML escapes them once.
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('data-delivery-promise-arrival>Arrives Wed &amp; 2 Dec – Fri &amp; 4 Dec.</p>', $html);
    $this->assertStringNotContainsString('&amp;amp;', $html);
  }

  /**
   * A cutoff at the end of a day that has no midnight reads as the end.
   *
   * Clocks in Cairo jump from 00:00 to 01:00 on Friday 24 April 2026, so
   * Thursday ends at 01:00.
   */
  public function testEndOfDayWithoutMidnight(): void {
    $cairo = $this->createStoreIn('Africa/Cairo', 'Northwind Cairo', FALSE);
    $calendar = $this->createCalendar('cairo', 'Africa/Cairo', 'us_federal', [7 => '09:00-17:00', 5 => '']);
    $calendar->setWeekend([5, 6])->save();
    $this->createPolicy([
      'id' => 'cairo',
      'label' => 'Cairo',
      'calendar' => 'cairo',
      'cutoff' => '24:00',
      'clamp_to_closing' => FALSE,
      'stores' => [$cairo->uuid()],
      'weight' => -1,
    ]);
    $variation = $this->createVariation('NW-MUG', [$cairo]);
    $thursday = $this->at('2026-04-23 20:00', 'Africa/Cairo');
    $this->freezeClock($thursday->getTimestamp());
    $result = $this->calculator()->forPurchasable($variation, $cairo, '1', $thursday);
    $this->assertSame('2026-04-23T22:00:00+00:00', $result->getTimeline()?->current()->deadline->setTimezone(new \DateTimeZone('UTC'))->format('c'));
    $build = $this->container->get('commerce_delivery_promise.renderer')->build($result);
    $this->assertSame('Order by the end of Thu 23 Apr to ship the same day.', (string) $build['#ship_text']);
  }

  /**
   * A page with several promises expires when the first of them runs out.
   *
   * The lamp ships from a warehouse closed for most of December, so its
   * promise knows one deadline, today's; the tee's knows two weeks of them.
   * Kept past the lamp's deadline, the cached page would show the lamp with
   * no promise at all, whichever order the two are rendered in.
   */
  public function testPageWithSeveralPromises(): void {
    $north = $this->createCalendar('northwind', 'America/Chicago');
    for ($day = 1; $day <= 20; $day++) {
      $this->addDay($north, sprintf('2026-12-%02d', $day));
    }
    \Drupal::state()->set(WarehouseSubscriber::STATE, [
      'warehouses' => ['NW-' => ['calendar' => 'northwind']],
    ]);
    $renderer = $this->container->get('commerce_delivery_promise.renderer');
    $lamp = $renderer->build($this->calculator()->forPurchasable($this->createVariation('NW-LAMP', [$this->store]), $this->store));
    $tee = $renderer->build($this->calculator()->forPurchasable($this->createVariation('ACME-TEE', [$this->store]), $this->store));
    $this->assertCount(1, Json::decode($lamp['#attributes']['data-delivery-promise'])['segments']);

    foreach ([[$lamp, $tee], [$tee, $lamp]] as $children) {
      $page = ['first' => $children[0], 'second' => $children[1]];
      $this->container->get('renderer')->renderInIsolation($page);
      $response = new HtmlResponse();
      $response->setAttachments($page['#attached']);
      $event = new ResponseEvent($this->container->get('http_kernel'), Request::create('/product/1'), HttpKernelInterface::MAIN_REQUEST, $response);
      $this->container->get('commerce_delivery_promise.page_cache_expiry_subscriber')->onResponse($event);
      $this->assertSame(self::MONDAY + 4 * 3600, $response->getExpires()?->getTimestamp());
    }
  }

  /**
   * A cart's summary keeps the max-age of parts that change before it does.
   */
  public function testSummaryCacheability(): void {
    // The lamp ships from a warehouse with a 16:00 cutoff and two days of
    // handling, so it decides the cart's date until 16:00; the tee's 14:00
    // cutoff changes only the tee's own line.
    \Drupal::state()->set(WarehouseSubscriber::STATE, [
      'warehouses' => ['NW-' => ['cutoff' => '16:00', 'handling' => 2]],
    ]);
    $cart = $this->createCart($this->store, [
      [$this->createVariation('ACME-TEE', [$this->store]), '1'],
      [$this->createVariation('NW-LAMP', [$this->store]), '1'],
    ]);
    $summary = $this->container->get('commerce_delivery_promise.renderer')->buildSummary($this->calculator()->forOrder($cart));
    $this->assertSame(6 * 3600 - 1, $summary['#promise']['#cache']['max-age']);
    $this->assertCount(2, $summary['#parts']);
    $this->assertSame(4 * 3600 - 1, $summary['#cache']['max-age']);
  }

  /**
   * Placed orders use their own date format, which needs no year added.
   */
  public function testStoredDateFormat(): void {
    $order = $this->createCart($this->store, [[$this->createVariation('ACME-TEE', [$this->store]), '1']]);
    $renderer = $this->container->get('commerce_delivery_promise.renderer');
    $this->assertSame('D j M Y', $renderer->storedDateFormat($order, new CacheableMetadata()));
    $policy = $this->loadPolicy();
    $display = $policy->get('display');
    // cspell:disable-next-line
    $display['date_format'] = 'n月j日(D)';
    // cspell:disable-next-line
    $display['stored_date_format'] = 'Y年n月j日(D)';
    $policy->set('display', $display)->save();
    $cacheability = new CacheableMetadata();
    // cspell:disable-next-line
    $this->assertSame('Y年n月j日(D)', $renderer->storedDateFormat($order, $cacheability));
    $this->assertContains('config:commerce_delivery_promise.policy.acme', $cacheability->getCacheTags());
  }

  /**
   * Sentences, dates and date formats follow the page language.
   */
  public function testTranslation(): void {
    // cspell:disable
    ConfigurableLanguage::createFromLangcode('de')->save();
    $storage = $this->container->get('locale.storage');
    $translations = [
      ['Order by @time on @date to ship the same day.', '', 'Bis @time am @date bestellen, Versand am selben Tag.'],
      ['Arrives @earliest – @latest.', '', 'Lieferung @earliest – @latest'],
      ['Mon', '', 'Mo'],
      ['Wed', '', 'Mi'],
      ['Fri', '', 'Fr'],
      ['Nov', 'Abbreviated month name', 'Nov.'],
      ['Dec', 'Abbreviated month name', 'Dez.'],
    ];
    foreach ($translations as [$source, $context, $translation]) {
      $string = $storage->createString(['source' => $source, 'context' => $context])->save();
      $storage->createTranslation(['lid' => $string->lid, 'language' => 'de', 'translation' => $translation])->save();
    }
    // A German date format, as Configuration Translation would store it.
    $language_manager = $this->container->get('language_manager');
    $this->assertInstanceOf(ConfigurableLanguageManagerInterface::class, $language_manager);
    $language_manager->getLanguageConfigOverride('de', 'commerce_delivery_promise.policy.acme')
      ->set('display.date_format', 'D, j. M')
      ->set('display.time_format', 'H:i \U\h\r T')
      ->save();
    $this->config('system.site')->set('default_langcode', 'de')->save();
    $this->container->get('kernel')->rebuildContainer();

    $variation = $this->createVariation('ACME-TEE', [$this->store]);
    // The rebuilt container, with German as the default language.
    $build = \Drupal::service('commerce_delivery_promise.renderer')->build(\Drupal::service('commerce_delivery_promise.calculator')->forPurchasable($variation, $this->store));
    $this->assertSame('Bis 14:00 Uhr CST am Mo, 30. Nov. bestellen, Versand am selben Tag.', (string) $build['#ship_text']);
    $this->assertSame('Lieferung Mi, 2. Dez. – Fr, 4. Dez.', (string) $build['#arrival_text']);
    $payload = Json::decode($build['#attributes']['data-delivery-promise']);
    $this->assertSame('Mo, 30. Nov.', $payload['ship']['2026-11-30']);
    // Translated render arrays carry the language cache context.
    $metadata = BubbleableMetadata::createFromRenderArray($build);
    $this->assertNotContains('user', $metadata->getCacheContexts());
    // cspell:enable
  }

}
