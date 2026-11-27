<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\Hook\TokenHooks;
use Drupal\commerce_delivery_promise_test\FrozenTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the tokens for order emails and messages.
 */
#[CoversClass(TokenHooks::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class TokensTest extends DeliveryPromiseKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['commerce_delivery_promise_test'];

  /**
   * Tokens give the stored promise, in any date format.
   */
  public function testTokens(): void {
    $this->createPolicy();
    $tee = $this->createVariation('ACME-TEE', [$this->store]);
    $cart = $this->createCart($this->store, [[$tee, '1']]);
    $token = $this->container->get('token');

    // A cart has no stored promise yet.
    $this->assertSame('Ships: .', $token->replace('Ships: [commerce_order:delivery-ship-date].', ['commerce_order' => $cart]));

    FrozenTime::set($this->container->get('keyvalue'), $this->at('2026-11-30 15:00')->getTimestamp());
    $cart->getState()->applyTransitionById('place');
    $cart->save();
    $data = ['commerce_order' => $cart];

    $this->assertSame('Promised to ship on Tue 1 Dec 2026. Promised to arrive between Thu 3 Dec 2026 and Mon 7 Dec 2026.', $token->replace('[commerce_order:delivery-promise]', $data));
    $this->assertSame('Tue 1 Dec 2026', $token->replace('[commerce_order:delivery-ship-date]', $data));
    $this->assertSame('2026-12-01', $token->replace('[commerce_order:delivery-ship-date:custom:Y-m-d]', $data));
    $this->assertSame('2026-12-01', $token->replace('[commerce_order:delivery-ship-date:html_date]', $data));
    $this->assertSame('3 December', $token->replace('[commerce_order:delivery-earliest:custom:j F]', $data));
    $this->assertSame('Monday', $token->replace('[commerce_order:delivery-latest:custom:l]', $data));
    $this->assertSame('Thu 3 Dec 2026 – Mon 7 Dec 2026', $token->replace('[commerce_order:delivery-window]', $data));
    // An unknown format is left alone, as core's date tokens do.
    $this->assertSame('[commerce_order:delivery-ship-date:nope]', $token->replace('[commerce_order:delivery-ship-date:nope]', $data));

    // The token browser lists them.
    $info = $token->getInfo();
    $this->assertArrayHasKey('delivery-window', $info['tokens']['commerce_order']);

    // A named format ends in a time, which is a made-up midnight here; the
    // help points to formats without one instead.
    $this->assertStringContainsString('00:00', $token->replace('[commerce_order:delivery-ship-date:long]', $data));
    $description = (string) $info['tokens']['commerce_order']['delivery-ship-date']['description'];
    $this->assertStringContainsString(':html_date', $description);
    $this->assertStringContainsString(':custom:l j F Y', $description);
    $this->assertStringContainsString('reads 00:00', $description);
    $this->assertStringNotContainsString('<code>:long</code> or', $description);
  }

}
