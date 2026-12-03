<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Hook;

use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\commerce_delivery_promise\Render\PromiseRenderer;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\views\ViewExecutable;

/**
 * Hook implementations for Commerce Delivery Promise.
 */
class DeliveryPromiseHooks {

  use StringTranslationTrait;

  /**
   * The display component name used on variations and shipments.
   */
  public const COMPONENT = 'delivery_promise';

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads orders and order types.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $bundleInfo
   *   Lists variation and shipment types for the extra fields.
   * @param \Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface $calculator
   *   Calculates promises.
   * @param \Drupal\commerce_delivery_promise\Render\PromiseRenderer $renderer
   *   Renders them.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected DeliveryPromiseCalculatorInterface $calculator,
    protected PromiseRenderer $renderer,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name === 'entity.commerce_delivery_promise_policy.collection') {
      return '<p>' . $this->t("The first enabled policy, from the top, that applies to an order's store decides its promises. A policy with no stores applies to every store.") . '</p>';
    }
    if ($route_name !== 'help.page.commerce_delivery_promise') {
      return NULL;
    }
    $policies = Url::fromRoute('entity.commerce_delivery_promise_policy.collection')->toString();
    $calendars = Url::fromRoute('entity.business_calendar.collection')->toString();
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Commerce Delivery Promise tells shoppers when an order ships and when it arrives, such as "Order within 2 hours 14 minutes to ship today. Arrives Tue 2 Dec – Thu 4 Dec.", worked out from an order cutoff, business days and holidays, handling time, lead times and transit time. The countdown stays right on cached pages, and the promise is stored on each order when it is placed. For more information, see the <a href=":project">project page</a>.', [':project' => 'https://www.drupal.org/project/commerce_delivery_promise']) . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Setting up') . '</dt>';
    $output .= '<dd>' . $this->t('Create or import a <a href=":calendars">business calendar</a> with the days and hours orders are processed, then add a <a href=":policies">delivery promise policy</a>: the calendar, the order cutoff in the time zone of the store, the handling time and the transit time, with an own transit time for each shipping method if Commerce Shipping is installed. The policy form previews what a customer would be promised at any date and time.', [
      ':calendars' => $calendars,
      ':policies' => $policies,
    ]) . '</dd>';
    $output .= '<dt>' . $this->t('Lead times and backorders') . '</dt>';
    $output .= '<dd>' . $this->t("Tick the <em>Delivery lead time</em> trait on a product variation type to give its variations a lead time, for made-to-order items, and a backorder lead time. With Commerce Stock installed, an item whose stock does not cover the quantity is promised with its backorder lead time, or with the policy's; with neither, it is promised no date.") . '</dd>';
    $output .= '<dt>' . $this->t('Where promises show') . '</dt>';
    $output .= '<dd>' . $this->t('On product pages, as the <em>Delivery promise</em> field of the product variation display; on the cart page; in checkout, in the <em>Delivery promise</em> pane and next to each shipping option; and, for placed orders, on the order and on each shipment. Order receipts get a <code>delivery_promise</code> variable: the receipt template that comes with Commerce shows it per shipment with Commerce Shipping; otherwise print it in your receipt template or use the tokens below.') . '</dd>';
    $output .= '<dt>' . $this->t('Emails and messages') . '</dt>';
    $output .= '<dd>' . $this->t('Tokens such as <code>[commerce_order:delivery-promise]</code>, <code>[commerce_order:delivery-ship-date]</code> and <code>[commerce_order:delivery-window]</code> give the stored promise in order receipt subjects, the checkout completion message and other emails.') . '</dd>';
    $output .= '<dt>' . $this->t('From the command line') . '</dt>';
    $output .= '<dd>' . $this->t('With Drush, <code>drush delivery-promise:explain VARIATION</code> shows how a promise is worked out and <code>drush delivery-promise:order ORDER</code> shows what an order was promised.') . '</dd>';
    $output .= '</dl>';
    return $output;
  }

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   The theme hooks.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'commerce_delivery_promise' => [
        'variables' => [
          'ship_text' => NULL,
          'arrival_text' => NULL,
          'backordered' => FALSE,
          'label' => '',
          'subject' => '',
          'attributes' => [],
        ],
      ],
      'commerce_delivery_promise_summary' => [
        'variables' => [
          'title' => NULL,
          'promise' => [],
          'parts' => [],
          'parts_title' => NULL,
          'incomplete' => FALSE,
          'subject' => '',
          'attributes' => [],
        ],
      ],
      'commerce_delivery_promise_stored' => [
        'variables' => [
          'ship_text' => NULL,
          'arrival_text' => NULL,
          'backordered' => FALSE,
          'label' => '',
          'scope' => '',
          'parts' => [],
          'attributes' => [],
        ],
      ],
    ];
  }

  /**
   * Implements hook_entity_base_field_info().
   *
   * @return array<string, \Drupal\Core\Field\FieldDefinitionInterface>
   *   The order's stored promise field.
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'commerce_order') {
      return [];
    }
    $fields = [];
    $fields[StoredPromises::FIELD_NAME] = BaseFieldDefinition::create('commerce_delivery_promise')
      ->setLabel(new TranslatableMarkup('Delivery promise'))
      ->setDescription(new TranslatableMarkup('The ship dates and delivery windows promised when the order was placed, for the order, each shipment and each item.'))
      ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
      ->setTranslatable(FALSE)
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', TRUE)
      ->setDisplayOptions('view', [
        'type' => 'commerce_delivery_promise_stored',
        'label' => 'above',
        'weight' => 20,
      ]);
    return $fields;
  }

  /**
   * Implements hook_entity_extra_field_info().
   *
   * @return array<string, array<string, array<string, array<string, array<string, mixed>>>>>
   *   The display components.
   */
  #[Hook('entity_extra_field_info')]
  public function entityExtraFieldInfo(): array {
    $extra = [];
    foreach (array_keys($this->bundleInfo->getBundleInfo('commerce_product_variation')) as $bundle) {
      $extra['commerce_product_variation'][$bundle]['display'][self::COMPONENT] = [
        'label' => $this->t('Delivery promise'),
        'description' => $this->t('When an order placed now ships and arrives, with a countdown to the cutoff. Correct on cached pages.'),
        'weight' => 50,
        'visible' => TRUE,
      ];
    }
    if ($this->entityTypeManager->hasDefinition('commerce_shipment')) {
      foreach (array_keys($this->bundleInfo->getBundleInfo('commerce_shipment')) as $bundle) {
        $extra['commerce_shipment'][$bundle]['display'][self::COMPONENT] = [
          'label' => $this->t('Delivery promise'),
          'description' => $this->t('The ship date and delivery window promised for this shipment when its order was placed.'),
          'weight' => 50,
          'visible' => TRUE,
        ];
      }
    }
    return $extra;
  }

  /**
   * Implements hook_ENTITY_TYPE_view() for commerce_product_variation.
   *
   * The promise is a placeholder, so its max-age (the next cutoff) stays on
   * it alone and the product page around it caches as long as ever. BigPipe
   * is skipped for it: it is small and render-cached, and streaming it in
   * later would only move the page under the reader.
   *
   * @param array<string, mixed> $build
   *   The variation's render array.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The view display.
   * @param string $view_mode
   *   The view mode.
   */
  #[Hook('commerce_product_variation_view')]
  public function variationView(array &$build, EntityInterface $entity, EntityViewDisplayInterface $display, string $view_mode): void {
    $component = $display->getComponent(self::COMPONENT);
    // In the cart, and in checkout's order summary (view mode "summary",
    // beside the checkout pane and on the completion page of an order
    // already placed), the whole order's promise is shown instead; one line's
    // promise for a quantity of one, counting down to a cutoff for a new
    // order, would contradict it.
    if ($component === NULL || in_array($view_mode, ['cart', 'summary'], TRUE) || $entity->isNew()) {
      return;
    }
    $build[self::COMPONENT] = [
      '#lazy_builder' => [
        'commerce_delivery_promise.lazy_builders:purchasable',
        [$entity->getEntityTypeId(), (string) $entity->id()],
      ],
      '#create_placeholder' => TRUE,
      '#placeholder_strategy_denylist' => [
        'Drupal\big_pipe\Render\Placeholder\BigPipeStrategy' => TRUE,
      ],
      // Render-cached on its own, until the next cutoff or a change to
      // anything it depends on.
      '#cache' => [
        'keys' => ['commerce_delivery_promise', $entity->getEntityTypeId(), (string) $entity->id()],
      ],
      '#weight' => $component['weight'] ?? 50,
    ];
  }

  /**
   * Implements hook_ENTITY_TYPE_view() for commerce_shipment.
   *
   * Shows what was stored when the order was placed; shipments of carts in
   * checkout get their promise from the checkout pane and shipping options.
   *
   * @param array<string, mixed> $build
   *   The shipment's render array.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The view display.
   * @param string $view_mode
   *   The view mode.
   */
  #[Hook('commerce_shipment_view')]
  public function shipmentView(array &$build, EntityInterface $entity, EntityViewDisplayInterface $display, string $view_mode): void {
    $component = $display->getComponent(self::COMPONENT);
    if ($component === NULL || $entity->isNew() || !method_exists($entity, 'getOrder')) {
      return;
    }
    $order = $entity->getOrder();
    if (!$order instanceof OrderInterface) {
      return;
    }
    $cacheability = CacheableMetadata::createFromObject($order);
    $item = StoredPromises::forShipment($order, (int) $entity->id());
    $element = [];
    if ($item !== NULL) {
      $element = $this->renderer->buildStored($item, $this->renderer->storedDateFormat($order, $cacheability));
      $element['#weight'] = $component['weight'] ?? 50;
    }
    $cacheability->applyTo($element);
    $build[self::COMPONENT] = $element;
  }

  /**
   * Implements hook_entity_field_access().
   *
   * A stored promise is a record of what the customer was told; no form,
   * REST or JSON:API request may change it.
   *
   * @param string $operation
   *   The operation, view or edit.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user.
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>|null $items
   *   The field values, if any.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation === 'edit' && $field_definition->getName() === StoredPromises::FIELD_NAME && $field_definition->getTargetEntityTypeId() === 'commerce_order') {
      return AccessResult::forbidden('A delivery promise is stored when the order is placed and cannot be edited.');
    }
    return AccessResult::neutral();
  }

  /**
   * Implements hook_form_alter().
   *
   * Adds the cart's promise to each cart form, whichever View the order
   * type uses for it.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The form ID.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if (!str_starts_with($form_id, 'views_form_')) {
      return;
    }
    $view = $form_state->getBuildInfo()['args'][0] ?? NULL;
    if (!$view instanceof ViewExecutable || !in_array($view->id(), $this->cartViewIds(), TRUE)) {
      return;
    }
    $order_id = $view->args[0] ?? NULL;
    $order = is_int($order_id) || is_string($order_id) ? $this->entityTypeManager->getStorage('commerce_order')->load($order_id) : NULL;
    if (!$order instanceof OrderInterface || !$order->hasItems()) {
      return;
    }
    $summary = $this->renderer->buildSummary($this->calculator->forOrder($order));
    if (isset($summary['#theme'])) {
      $summary['#title'] = $this->t('Delivery estimate');
    }
    $form['delivery_promise'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['cart-delivery-promise']],
      '#weight' => 90,
      'summary' => $summary,
    ];
  }

  /**
   * Implements hook_preprocess_HOOK() for commerce_order_receipt.
   *
   * Offers the stored promise to receipt templates as delivery_promise. With
   * Commerce Shipping, each shipment's promise is already in the receipt's
   * shipping information.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_commerce_order_receipt')]
  public function preprocessCommerceOrderReceipt(array &$variables): void {
    $order = $variables['order_entity'] ?? NULL;
    if (!$order instanceof OrderInterface) {
      return;
    }
    $item = StoredPromises::forOrder($order);
    $cacheability = new CacheableMetadata();
    $variables['delivery_promise'] = $item !== NULL ? $this->renderer->buildStored($item, $this->renderer->storedDateFormat($order, $cacheability)) : [];
  }

  /**
   * Returns the machine names of the Views used as cart forms.
   *
   * @return list<string>
   *   View IDs.
   */
  protected function cartViewIds(): array {
    $ids = ['commerce_cart_form'];
    // Order types are configuration, a handful per site.
    foreach ($this->entityTypeManager->getStorage('commerce_order_type')->loadMultiple() as $order_type) {
      if (method_exists($order_type, 'getThirdPartySetting')) {
        $ids[] = (string) $order_type->getThirdPartySetting('commerce_cart', 'cart_form_view', 'commerce_cart_form');
      }
    }
    return array_values(array_unique($ids));
  }

}
