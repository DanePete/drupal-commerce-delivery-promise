<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_checkout\Entity\CheckoutFlow;
use Drupal\commerce_delivery_promise\Plugin\Commerce\CheckoutPane\DeliveryPromisePane;
use Drupal\commerce_delivery_promise\Plugin\Field\FieldFormatter\StoredPromiseFormatter;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_delivery_promise_test\EventSubscriber\WarehouseSubscriber;
use Drupal\commerce_delivery_promise_test\FrozenTime;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Form\FormState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the stored promise formatter and the checkout pane's settings.
 */
#[CoversClass(StoredPromiseFormatter::class)]
#[CoversClass(DeliveryPromisePane::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class DisplayTest extends DeliveryPromiseKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'commerce_cart',
    'commerce_checkout',
    'commerce_delivery_promise_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['commerce_checkout']);
    $this->createPolicy();
    $this->createCalendar('northwind', 'America/Chicago');
    \Drupal::state()->set(WarehouseSubscriber::STATE, [
      'warehouses' => ['NW-' => ['calendar' => 'northwind', 'cutoff' => '12:00']],
    ]);
    FrozenTime::set($this->container->get('keyvalue'), $this->at('2026-11-30 13:00')->getTimestamp());
  }

  /**
   * Builds a cart with a tee from Acme and a lamp from Northwind.
   */
  private function cart(): OrderInterface {
    return $this->createCart($this->store, [
      [$this->createVariation('ACME-TEE', [$this->store]), '1'],
      [$this->createVariation('NW-LAMP', [$this->store]), '1'],
    ]);
  }

  /**
   * Renders a render array to a string.
   *
   * @param array<string, mixed> $build
   *   The render array.
   */
  private function html(array $build): string {
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * The order's stored promise, with and without its parts.
   */
  public function testFormatter(): void {
    $order = $this->cart();
    $order->getState()->applyTransitionById('place');
    $order->save();
    $order = Order::load($order->id());
    $this->assertInstanceOf(OrderInterface::class, $order);
    $field = $order->get(StoredPromises::FIELD_NAME);

    // At 13:00 the tee made Acme's 14:00 cutoff and the lamp missed
    // Northwind's noon: the order ships complete on Tuesday.
    $html = $this->html($field->view(['type' => 'commerce_delivery_promise_stored', 'label' => 'hidden']));
    $this->assertStringContainsString('Promised to ship on Tue 1 Dec 2026.', $html);
    $this->assertStringContainsString('Acme ACME-TEE', $html);
    $this->assertStringContainsString('Promised to ship on Mon 30 Nov 2026.', $html);
    $this->assertStringContainsString('Acme NW-LAMP', $html);

    $html = $this->html($field->view([
      'type' => 'commerce_delivery_promise_stored',
      'label' => 'hidden',
      'settings' => ['breakdown' => FALSE, 'date_format' => 'Y-m-d'],
    ]));
    $this->assertStringContainsString('Promised to ship on 2026-12-01.', $html);
    $this->assertStringNotContainsString('Acme ACME-TEE', $html);

    // A cart has nothing stored.
    $this->assertSame([], $this->cart()->get(StoredPromises::FIELD_NAME)->view(['type' => 'commerce_delivery_promise_stored'])[0] ?? []);
  }

  /**
   * The checkout pane, its summary and its setting.
   */
  public function testPane(): void {
    $flow = CheckoutFlow::load('default');
    $this->assertNotNull($flow);
    $manager = $this->container->get('plugin.manager.commerce_checkout_pane');
    $pane = $manager->createInstance('commerce_delivery_promise', [], $flow->getPlugin());
    $this->assertInstanceOf(DeliveryPromisePane::class, $pane);
    $this->assertSame('review', $pane->getStepId());
    $pane->setOrder($this->cart());
    $this->assertTrue($pane->isVisible());
    $form_state = new FormState();
    $complete = [];
    $html = $this->html($pane->buildPaneForm([], $form_state, $complete));
    $this->assertStringContainsString('Order by 12:00 CST on Tue 1 Dec to ship the same day.', $html);
    $this->assertStringContainsString('Delivery by item', $html);
    $this->assertStringContainsString('Lists each shipment or item when their promises differ: Yes', $pane->buildConfigurationSummary());

    $pane = $manager->createInstance('commerce_delivery_promise', ['breakdown' => FALSE], $flow->getPlugin());
    assert($pane instanceof DeliveryPromisePane);
    $pane->setOrder($this->cart());
    $html = $this->html($pane->buildPaneForm([], $form_state, $complete));
    $this->assertStringContainsString('Order by 12:00 CST on Tue 1 Dec to ship the same day.', $html);
    $this->assertStringNotContainsString('Delivery by item', $html);
    $this->assertStringContainsString('Lists each shipment or item when their promises differ: No', $pane->buildConfigurationSummary());
    $form = $pane->buildConfigurationForm([], new FormState());
    $this->assertArrayHasKey('breakdown', $form);
  }

}
