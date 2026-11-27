<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\FunctionalJavascript;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the countdown rolling past cutoffs on an anonymous page-cached page.
 *
 * The browser's clock is replaced, so no test waits for real time to pass.
 */
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class CountdownTest extends DeliveryPromiseWebDriverTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['page_cache'];

  /**
   * The selector of the first promise's ship sentence.
   */
  private const SHIP = '[data-delivery-promise] [data-delivery-promise-ship]';

  /**
   * The selector of the first promise's arrival sentence.
   */
  private const ARRIVAL = '[data-delivery-promise] [data-delivery-promise-arrival]';

  /**
   * Records what is announced to screen readers.
   */
  private function spyOnAnnouncements(): void {
    $this->getSession()->executeScript('window.cdpAnnounced = []; const announce = Drupal.announce; Drupal.announce = (text, priority) => { window.cdpAnnounced.push(text); return announce(text, priority); };');
  }

  /**
   * Returns what has been announced since the spy started, and resets it.
   *
   * @return list<string>
   *   The announcements.
   */
  private function announced(): array {
    $announced = (array) $this->getSession()->evaluateScript('window.cdpAnnounced.splice(0)');
    return array_values(array_map('strval', $announced));
  }

  /**
   * The countdown ticks, rolls past cutoffs and changes day, from cached HTML.
   */
  public function testRollingPastCutoffs(): void {
    $this->createPolicy();
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $url = $product?->toUrl();
    $this->assertNotNull($url);

    // The real browser clock is days behind the page, which cannot have been
    // made in the future: the clock is provably wrong, so the script keeps to
    // the server's sentence, true whatever the time is.
    $this->drupalGet($url);
    $this->assertSession()->waitForElement('css', '[data-delivery-promise][data-once]');
    $this->assertSession()->elementTextEquals('css', self::SHIP, 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');

    // With a clock that agrees with the page, it counts down.
    $this->setBrowserClock('2026-11-30 10:00');
    $this->waitForText(self::SHIP, 'Order within 4 hours to ship today.');
    $this->assertSession()->elementExists('css', self::SHIP . ' .delivery-promise__countdown[role="timer"]');
    $this->assertSession()->elementTextEquals('css', self::ARRIVAL, 'Arrives Wed 2 Dec – Fri 4 Dec.');
    $this->spyOnAnnouncements();

    // Ticks are silent.
    $this->setBrowserClock('2026-11-30 13:58:30');
    $this->waitForText(self::SHIP, 'Order within 2 minutes to ship today.');
    $this->assertSame('2 minutes', $this->getSession()->evaluateScript('document.querySelector("[role=timer]").textContent'));
    $this->assertSame([], $this->announced());

    // Past the cutoff: tomorrow's promise, announced once, politely.
    $this->setBrowserClock('2026-11-30 14:00:05');
    $this->waitForText(self::SHIP, 'Ships tomorrow.');
    $this->assertSession()->elementTextEquals('css', self::ARRIVAL, 'Arrives Thu 3 Dec – Mon 7 Dec.');
    $this->assertSame(['Ships tomorrow. Arrives Thu 3 Dec – Mon 7 Dec.'], $this->announced());
    $this->assertTrue($this->getSession()->wait(5000, 'document.getElementById("drupal-live-announce") && document.getElementById("drupal-live-announce").textContent.indexOf("Ships tomorrow.") !== -1'));
    $this->assertSame('polite', $this->getSession()->evaluateScript('document.getElementById("drupal-live-announce").getAttribute("aria-live")'));

    // After midnight the same deadline is today's.
    $this->setBrowserClock('2026-12-01 00:30');
    $this->waitForText(self::SHIP, 'Ships today.');
    $this->assertSame([], $this->announced());
    $this->setBrowserClock('2026-12-01 03:00');
    $this->waitForText(self::SHIP, 'Order within 11 hours to ship today.');

    // A weekend away, the countdown names the day.
    $this->setBrowserClock('2026-12-04 16:00');
    $this->waitForText(self::SHIP, 'Ships on Mon 7 Dec.');
    $this->setBrowserClock('2026-12-07 02:30');
    $this->waitForText(self::SHIP, 'Order within 11 hours 30 minutes to ship today.');

    // Two days later the server has moved on, but the internal page cache
    // still serves Monday's HTML; the script works out Wednesday's promise
    // from it.
    $this->freeze('2026-12-02 13:00');
    $this->drupalGet($url);
    $generated = $this->getSession()->evaluateScript('JSON.parse(document.querySelector("[data-delivery-promise]").getAttribute("data-delivery-promise")).generated');
    $this->assertSame($this->at('2026-11-30 10:00')->getTimestamp(), $generated, 'The page came from the page cache.');
    $this->setBrowserClock('2026-12-02 13:00');
    $this->waitForText(self::SHIP, 'Order within 1 hour to ship today.');
    $this->assertSession()->elementTextEquals('css', self::ARRIVAL, 'Arrives Fri 4 Dec – Tue 8 Dec.');

    // Beyond everything the page knows it says nothing rather than
    // something wrong.
    $this->spyOnAnnouncements();
    $this->setBrowserClock('2026-12-20 10:00');
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelector("[data-delivery-promise]").hidden'));
    $this->assertSame(['A delivery estimate on this page has expired.'], $this->announced());
  }

  /**
   * Several promises changing at once are announced as one; AJAX too.
   */
  public function testSeveralPromises(): void {
    $this->createPolicy();
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $this->drupalGet((string) $product?->toUrl()->toString());
    $this->setBrowserClock('2026-11-30 10:00');
    $this->waitForText(self::SHIP, 'Order within 4 hours to ship today.');
    // Content added later, as AJAX does, is picked up by the behavior.
    $this->getSession()->executeScript('const copy = document.querySelector("[data-delivery-promise]").cloneNode(true); copy.removeAttribute("data-once"); copy.id = "copy"; document.body.appendChild(copy); Drupal.attachBehaviors(copy);');
    $this->spyOnAnnouncements();
    $this->setBrowserClock('2026-11-30 14:00:05');
    $this->waitForText('#copy [data-delivery-promise-ship]', 'Ships tomorrow.');
    $this->assertSame(['Delivery estimates on this page have been updated.'], $this->announced());
  }

  /**
   * Translated sentences keep the countdown wherever the language puts it.
   */
  public function testTranslatedRightToLeft(): void {
    $this->createPolicy();
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $this->drupalGet((string) $product?->toUrl()->toString());
    $this->setBrowserClock('2026-11-30 10:00');
    $this->waitForText(self::SHIP, 'Order within 4 hours to ship today.');
    // cspell:disable
    // An Arabic translation. drupal.js reads its translations once, as the
    // page loads, so the test wraps Drupal.t to look them up the same way.
    $this->getSession()->executeScript(<<<'JS'
      document.documentElement.dir = 'rtl';
      document.documentElement.lang = 'ar';
      const translations = {
        'Order within @countdown to ship today.': 'اطلب خلال @countdown ليُشحن اليوم.',
        'Ships on @date.': 'يُشحن يوم @date.'
      };
      const t = Drupal.t;
      Drupal.t = (str, args, options) => t(translations[str] || str, args, options);
      JS);
    $this->setBrowserClock('2026-11-30 13:00');
    $this->waitForText(self::SHIP, 'اطلب خلال 1 hour ليُشحن اليوم.');
    $this->assertSame('1 hour', $this->getSession()->evaluateScript('document.querySelector("[role=timer]").textContent'));
    $this->setBrowserClock('2026-12-04 16:00');
    $this->waitForText(self::SHIP, 'يُشحن يوم Mon 7 Dec.');
    // cspell:enable
  }

  /**
   * Opens a product page and returns once the countdown has attached.
   */
  private function openProduct(): void {
    $this->createPolicy();
    $product = $this->createVariation('ACME-TEE', [$this->store])->getProduct();
    $this->drupalGet((string) $product?->toUrl()->toString());
    $this->assertSession()->waitForElement('css', '[data-delivery-promise][data-once]');
  }

  /**
   * Adds a copy of the promise whose payload says when it was built.
   *
   * @param string $generated
   *   The server's time when the page was built, in Chicago.
   * @param bool $fresh
   *   Whether the page is built for each request, never cached.
   * @param string $now
   *   The browser's clock, in Chicago, as the copy attaches.
   */
  private function addCopy(string $generated, bool $fresh, string $now): void {
    $generated_seconds = $this->at($generated)->getTimestamp();
    $milliseconds = $this->at($now)->getTimestamp() * 1000;
    $fresh_flag = $fresh ? 'true' : 'false';
    $this->getSession()->executeScript(<<<JS
      Drupal.commerceDeliveryPromise.now = () => $milliseconds;
      Drupal.commerceDeliveryPromise.visitorTimezone = () => 'America/Chicago';
      const copy = document.querySelector('[data-delivery-promise]').cloneNode(true);
      copy.removeAttribute('data-once');
      copy.id = 'copy';
      const data = JSON.parse(copy.getAttribute('data-delivery-promise'));
      data.generated = $generated_seconds;
      if ($fresh_flag) {
        data.fresh = 1;
      }
      copy.setAttribute('data-delivery-promise', JSON.stringify(data));
      document.body.appendChild(copy);
      Drupal.attachBehaviors(copy);
      JS);
  }

  /**
   * Moves the browser's clock on without measuring it again.
   *
   * What a page's own time was measured against is kept, as when time passes
   * after the page has loaded.
   */
  private function advanceBrowserClock(string $time): void {
    $milliseconds = $this->at($time)->getTimestamp() * 1000;
    $this->getSession()->executeScript("Drupal.commerceDeliveryPromise.now = () => $milliseconds; Drupal.commerceDeliveryPromise.refresh();");
  }

  /**
   * A slow clock on a page built for the request is corrected both ways.
   *
   * The checkout review is such a page. Its payload holds the server's time,
   * so a visitor whose clock is half an hour slow still reads "ships
   * tomorrow" the moment the cutoff passes, not half an hour later.
   */
  public function testSlowClockOnFreshPage(): void {
    $this->openProduct();
    // Built at 13:40, the cutoff is at 14:00, the browser says 13:10.
    $this->addCopy('2026-11-30 13:40', TRUE, '2026-11-30 13:10');
    $this->waitForText('#copy [data-delivery-promise-ship]', 'Order within 20 minutes to ship today.');
    // Twenty-five minutes later by the browser: 14:05, in truth.
    $this->advanceBrowserClock('2026-11-30 13:35');
    $this->waitForText('#copy [data-delivery-promise-ship]', 'Ships tomorrow.');
    // A fast clock is corrected too: it says 14:30, the server's time is 13:50.
    $this->getSession()->executeScript('document.getElementById("copy").remove();');
    $this->addCopy('2026-11-30 13:50', TRUE, '2026-11-30 14:30');
    $this->waitForText('#copy [data-delivery-promise-ship]', 'Order within 10 minutes to ship today.');
  }

  /**
   * A clock that is provably slow on a possibly cached page is not trusted.
   *
   * Such a page only knows it was built no later than now, so a slow clock
   * cannot be corrected by the amount it is slow; the script says nothing
   * relative, and the server's sentence stays. Never "ship today" too late.
   */
  public function testSlowClockOnCachedPage(): void {
    $this->openProduct();
    $this->addCopy('2026-11-30 13:40', FALSE, '2026-11-30 13:10');
    $this->assertSession()->waitForElement('css', '#copy[data-once]');
    $this->assertSession()->elementTextEquals('css', '#copy [data-delivery-promise-ship]', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');
    // Even when the browser's time passes the cutoff by its own reckoning.
    $this->advanceBrowserClock('2026-11-30 13:35');
    $this->assertSession()->elementTextEquals('css', '#copy [data-delivery-promise-ship]', 'Order by 14:00 CST on Mon 30 Nov to ship the same day.');

    // A minute or so of drift is within what a clock may be off.
    $this->getSession()->executeScript('document.getElementById("copy").remove();');
    $this->addCopy('2026-11-30 13:40', FALSE, '2026-11-30 13:39');
    $this->waitForText('#copy [data-delivery-promise-ship]', 'Order within 20 minutes to ship today.');
  }

  /**
   * The countdown wakes itself, with no help from the test.
   *
   * A running clock starts three seconds before the cutoff, and the test
   * only waits for the text to change. A script that never schedules its
   * next update leaves the promise frozen in every real browser, and the
   * other tests, which refresh it by hand, could not tell.
   */
  public function testCountdownAdvancesByItself(): void {
    $this->openProduct();
    $base = $this->at('2026-11-30 13:59:57')->getTimestamp() * 1000;
    $this->getSession()->executeScript("const start = Date.now(); Drupal.commerceDeliveryPromise.now = () => $base + (Date.now() - start); Drupal.commerceDeliveryPromise.visitorTimezone = () => 'America/Chicago'; Drupal.commerceDeliveryPromise.resync();");
    $this->waitForText(self::SHIP, 'Order within 1 minute to ship today.');
    // Nothing else is done: the next update has to come from the script.
    $this->waitForText(self::SHIP, 'Ships tomorrow.');
    $this->assertSession()->elementTextEquals('css', self::ARRIVAL, 'Arrives Thu 3 Dec – Mon 7 Dec.');
  }

  /**
   * The wake-up times keep the minute right and never pass a deadline.
   *
   * Timers are captured instead of run, so the arithmetic is tested exactly:
   * the next update is when the shown minute changes or the deadline
   * passes, a minute at most, and rounded up to a whole second.
   */
  public function testWakeUpTimes(): void {
    $this->openProduct();
    $this->getSession()->executeScript('window.cdpDelays = []; window.setTimeout = (callback, delay) => { window.cdpDelays.push(delay); return 0; };');
    $delay = function (string $time, int $extra_milliseconds = 0): ?int {
      $milliseconds = $this->at($time)->getTimestamp() * 1000 + $extra_milliseconds;
      $this->getSession()->executeScript("window.cdpDelays.length = 0; Drupal.commerceDeliveryPromise.now = () => $milliseconds; Drupal.commerceDeliveryPromise.visitorTimezone = () => 'America/Chicago'; Drupal.commerceDeliveryPromise.resync();");
      // Drupal.announce() debounces with a 200 ms timer of its own; the
      // countdown never waits less than a second.
      $delays = array_filter((array) $this->getSession()->evaluateScript('window.cdpDelays'), static fn ($delay): bool => $delay >= 1000);
      return $delays === [] ? NULL : (int) end($delays);
    };
    // Four hours out, on the minute: a minute.
    $this->assertSame(60000, $delay('2026-11-30 10:00'));
    // Twenty seconds into a minute: the shown minute turns in forty.
    $this->assertSame(40000, $delay('2026-11-30 10:00:20'));
    // Ninety seconds out: thirty, when the minutes change.
    $this->assertSame(30000, $delay('2026-11-30 13:58:30'));
    // Exactly a minute out: a minute, not zero.
    $this->assertSame(60000, $delay('2026-11-30 13:59:00'));
    // Half a second out: rounded up, so it wakes after the deadline.
    $this->assertSame(1000, $delay('2026-11-30 13:59:59', 500));
    // With every deadline passed, nothing is scheduled at all.
    $this->assertNull($delay('2026-12-20 10:00'));
  }

  /**
   * The countdown element stays put while its number changes.
   *
   * A screen reader's cursor on the timer would be lost every minute if it
   * were replaced.
   */
  public function testTimerElementIsKept(): void {
    $this->openProduct();
    $this->setBrowserClock('2026-11-30 13:58:30');
    $this->waitForText(self::SHIP, 'Order within 2 minutes to ship today.');
    $this->getSession()->executeScript('window.cdpTimer = document.querySelector("[role=timer]");');
    $this->setBrowserClock('2026-11-30 13:59:10');
    $this->waitForText(self::SHIP, 'Order within 1 minute to ship today.');
    $this->assertTrue((bool) $this->getSession()->evaluateScript('window.cdpTimer === document.querySelector("[role=timer]") && window.cdpTimer.isConnected'));
  }

  /**
   * A visitor on another day than the store is told the date, not "today".
   */
  public function testVisitorOnAnotherDay(): void {
    $this->openProduct();
    $this->setBrowserClock('2026-11-30 10:00');
    $this->waitForText(self::SHIP, 'Order within 4 hours to ship today.');
    // 10:00 in Chicago is already Tuesday in Tokyo.
    $this->getSession()->executeScript("Drupal.commerceDeliveryPromise.visitorTimezone = () => 'Asia/Tokyo'; Drupal.commerceDeliveryPromise.refresh();");
    $this->waitForText(self::SHIP, 'Order within 4 hours to ship on Mon 30 Nov.');
    $this->getSession()->executeScript("Drupal.commerceDeliveryPromise.visitorTimezone = () => 'America/Denver'; Drupal.commerceDeliveryPromise.refresh();");
    $this->waitForText(self::SHIP, 'Order within 4 hours to ship today.');
  }

}
