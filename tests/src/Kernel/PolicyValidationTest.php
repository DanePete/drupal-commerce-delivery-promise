<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_delivery_promise\Kernel;

use Drupal\commerce_delivery_promise\Entity\PromisePolicy;
use Drupal\commerce_delivery_promise\Plugin\Validation\Constraint\TransitRangeConstraintValidator;
use Drupal\commerce_delivery_promise\Plugin\Validation\Constraint\UniqueValuesConstraintValidator;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\KernelTests\Core\Config\ConfigEntityValidationTestBase;
use Drupal\Tests\commerce_delivery_promise\Traits\PromiseFixturesTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that delivery promise policies are fully validatable configuration.
 *
 * Core's base test checks machine names, labels, langcodes, required keys
 * and values; the tests below add the policy's own constraints, so a policy
 * written by a deploy script or a recipe is checked as strictly as one
 * saved through the form.
 */
#[CoversClass(PromisePolicy::class)]
#[CoversClass(TransitRangeConstraintValidator::class)]
#[CoversClass(UniqueValuesConstraintValidator::class)]
#[Group('commerce_delivery_promise')]
#[RunTestsInSeparateProcesses]
final class PolicyValidationTest extends ConfigEntityValidationTestBase {

  use PromiseFixturesTrait;

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'address',
    'business_calendar',
    'commerce',
    'commerce_delivery_promise',
    'commerce_number_pattern',
    'commerce_order',
    'commerce_price',
    'commerce_product',
    'commerce_store',
    'entity',
    'entity_reference_revisions',
    'field',
    'options',
    'path',
    'path_alias',
    'profile',
    'state_machine',
    'text',
    'user',
    'views',
  ];

  /**
   * {@inheritdoc}
   *
   * Core's base class documents this as string[], but its own tests and
   * assertValidationErrors() take a list of messages per property.
   *
   * @phpstan-ignore property.defaultValue
   */
  protected static array $propertiesWithRequiredKeys = [
    'transit' => [
      "'calendar' is a required key.",
      "'min' is a required key.",
      "'max' is a required key.",
    ],
    'display' => [
      "'countdown_hours' is a required key.",
      "'horizon_days' is a required key.",
      "'date_format' is a required key.",
      "'time_format' is a required key.",
      "'stored_date_format' is a required key.",
      "'rate_estimates' is a required key.",
    ],
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $propertiesWithOptionalValues = [
    '_core',
    'third_party_settings',
    'backorder_days',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Only the variation type the policy names is needed.
    ProductVariationType::create(['id' => 'default', 'label' => 'Default', 'orderItemType' => 'default'])->save();
    $this->createCalendar('acme', 'America/Chicago');
    $this->createCalendar('carriers', 'America/Chicago');
    $this->entity = PromisePolicy::create([
      'id' => 'acme',
      'label' => 'Acme warehouse',
      'weight' => 0,
      'stores' => ['4f5c2a6e-2b0e-4b8a-9d0b-6f1a2c3d4e5f'],
      'variation_types' => ['default'],
      'calendar' => 'acme',
      'cutoff' => '14:00',
      'clamp_to_closing' => TRUE,
      'handling_days' => 1,
      'backorder_days' => 7,
      'transit' => ['calendar' => 'carriers', 'min' => 2, 'max' => 4],
      'shipping_methods' => [
        ['shipping_method' => '0e4b1e2c-7d3a-4f5b-8c6d-1a2b3c4d5e6f', 'calendar' => NULL, 'min' => 1, 'max' => 1],
      ],
      'display' => PromisePolicy::DEFAULT_DISPLAY,
    ]);
    $this->entity->save();
  }

  /**
   * The cutoff is a 24-hour time.
   */
  #[DataProvider('providerCutoff')]
  public function testCutoff(string $cutoff, bool $valid): void {
    $this->entity->set('cutoff', $cutoff);
    $expected = $valid ? [] : ['cutoff' => 'The cutoff must be a 24-hour time between 00:00 and 24:00, such as 14:00.'];
    if ($cutoff === '') {
      $expected = ['cutoff' => 'This value should not be blank.'];
    }
    $this->assertValidationErrors($expected);
  }

  /**
   * Cutoffs.
   *
   * @return array<string, array{string, bool}>
   *   Cutoffs and whether they are valid.
   */
  public static function providerCutoff(): array {
    return [
      'midnight' => ['00:00', TRUE],
      'end of the day' => ['24:00', TRUE],
      'afternoon' => ['16:30', TRUE],
      'twelve-hour' => ['4:30 pm', FALSE],
      'single digit' => ['9:00', FALSE],
      'past the end' => ['24:30', FALSE],
      'empty' => ['', FALSE],
    ];
  }

  /**
   * Calendars must exist; the transit calendar may be empty.
   */
  public function testCalendars(): void {
    $this->entity->set('calendar', 'missing');
    $this->assertValidationErrors(['calendar' => "The 'business_calendar.business_calendar.missing' config does not exist."]);
    $this->entity->set('calendar', 'acme');
    $this->entity->set('transit', ['calendar' => NULL, 'min' => NULL, 'max' => NULL]);
    $this->assertValidationErrors([]);
    $this->entity->set('transit', ['calendar' => 'missing', 'min' => 1, 'max' => 2]);
    $this->assertValidationErrors(['transit.calendar' => "The 'business_calendar.business_calendar.missing' config does not exist."]);
  }

  /**
   * Transit times need both ends, in order.
   */
  public function testTransitRange(): void {
    $this->entity->set('transit', ['calendar' => NULL, 'min' => 3, 'max' => NULL]);
    $this->assertValidationErrors(['transit.max' => 'Give both the fewest and the most days in transit, or neither.']);
    $this->entity->set('transit', ['calendar' => NULL, 'min' => 5, 'max' => 2]);
    $this->assertValidationErrors(['transit.min' => 'The fewest days in transit (<em class="placeholder">5</em>) cannot be more than the most (<em class="placeholder">2</em>).']);
    $this->entity->set('transit', ['calendar' => NULL, 'min' => -1, 'max' => 400]);
    $this->assertValidationErrors([
      'transit.min' => 'This value should be between <em class="placeholder">0</em> and <em class="placeholder">365</em>.',
      'transit.max' => 'This value should be between <em class="placeholder">0</em> and <em class="placeholder">365</em>.',
    ]);
  }

  /**
   * A shipping method is listed once, with a valid range.
   */
  public function testShippingMethods(): void {
    $row = ['shipping_method' => '0e4b1e2c-7d3a-4f5b-8c6d-1a2b3c4d5e6f', 'calendar' => NULL, 'min' => 1, 'max' => 2];
    $this->entity->set('shipping_methods', [$row, $row]);
    $this->assertValidationErrors(['shipping_methods.1.shipping_method' => 'The value <em class="placeholder">0e4b1e2c-7d3a-4f5b-8c6d-1a2b3c4d5e6f</em> is listed more than once.']);
    $this->entity->set('shipping_methods', [['min' => 4, 'max' => 2] + $row]);
    $this->assertValidationErrors(['shipping_methods.0.min' => 'The fewest days in transit (<em class="placeholder">4</em>) cannot be more than the most (<em class="placeholder">2</em>).']);
    $this->entity->set('shipping_methods', [['shipping_method' => 'not-a-uuid'] + $row]);
    $this->assertValidationErrors(['shipping_methods.0.shipping_method' => 'This is not a valid UUID.']);
  }

  /**
   * Stores are UUIDs listed once; variation types must exist.
   */
  public function testScope(): void {
    $uuid = '4f5c2a6e-2b0e-4b8a-9d0b-6f1a2c3d4e5f';
    $this->entity->set('stores', [$uuid, $uuid]);
    $this->assertValidationErrors(['stores.1' => 'The value <em class="placeholder">' . $uuid . '</em> is listed more than once.']);
    $this->entity->set('stores', []);
    $this->entity->set('variation_types', ['default', 'missing']);
    $this->assertValidationErrors(['variation_types.1' => "The 'commerce_product.commerce_product_variation_type.missing' config does not exist."]);
  }

  /**
   * Day counts and display settings stay within their ranges.
   */
  public function testRanges(): void {
    $this->entity->set('handling_days', 366);
    $this->entity->set('backorder_days', -1);
    $display = PromisePolicy::DEFAULT_DISPLAY;
    $display['horizon_days'] = 0;
    $display['countdown_hours'] = 169;
    $display['date_format'] = '';
    $this->entity->set('display', $display);
    $this->assertValidationErrors([
      'handling_days' => 'This value should be between <em class="placeholder">0</em> and <em class="placeholder">365</em>.',
      'backorder_days' => 'This value should be between <em class="placeholder">0</em> and <em class="placeholder">365</em>.',
      'display.countdown_hours' => 'This value should be between <em class="placeholder">0</em> and <em class="placeholder">168</em>.',
      'display.horizon_days' => 'This value should be between <em class="placeholder">1</em> and <em class="placeholder">60</em>.',
      'display.date_format' => 'This value should not be blank.',
    ]);
  }

}
