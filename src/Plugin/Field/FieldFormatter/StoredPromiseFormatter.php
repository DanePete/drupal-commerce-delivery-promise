<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Plugin\Field\FieldFormatter;

use Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem;
use Drupal\commerce_delivery_promise\Render\PromiseRenderer;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the promise stored on a placed order.
 *
 * Nothing is recalculated: the order's record is shown as it was made, with
 * each shipment's or item's promise below it when they differ.
 *
 * @extends \Drupal\Core\Field\FormatterBase<\Drupal\Core\Field\FieldItemListInterface<\Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem>>
 */
#[FieldFormatter(
  id: 'commerce_delivery_promise_stored',
  label: new TranslatableMarkup('Stored delivery promise'),
  field_types: ['commerce_delivery_promise'],
)]
class StoredPromiseFormatter extends FormatterBase {

  /**
   * Renders the stored promises.
   */
  protected PromiseRenderer $renderer;

  /**
   * Loads shipments for their titles.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->renderer = $container->get('commerce_delivery_promise.renderer');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default settings.
   */
  public static function defaultSettings(): array {
    return [
      'date_format' => '',
      'breakdown' => TRUE,
    ] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getTargetEntityTypeId() === 'commerce_order';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The settings form.
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $elements = [];
    $elements['date_format'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Date format'),
      '#description' => $this->t("A PHP date format, such as <code>D j M Y</code>. Leave empty to use the date format for placed orders of the store's delivery promise policy (<code>D j M Y</code> when the store has none)."),
      '#default_value' => $this->getSetting('date_format'),
      '#size' => 20,
      '#maxlength' => 64,
    ];
    $elements['breakdown'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('List each shipment or item when their promises differ'),
      '#default_value' => (bool) $this->getSetting('breakdown'),
    ];
    return $elements;
  }

  /**
   * {@inheritdoc}
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The summary.
   */
  public function settingsSummary(): array {
    $format = (string) $this->getSetting('date_format');
    $summary = [];
    $summary[] = $format === ''
      ? $this->t("Date format: the policy's")
      : $this->t('Date format: @format', ['@format' => $format]);
    $summary[] = $this->getSetting('breakdown')
      ? $this->t('Lists shipments or items when they differ')
      : $this->t('The whole order only');
    return $summary;
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem> $items
   *   The stored promises.
   * @param string $langcode
   *   The language.
   *
   * @return array<int, array<string, mixed>>
   *   One element for the whole order.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $order = $items->getEntity();
    if (!$order instanceof OrderInterface) {
      return [];
    }
    $cacheability = new CacheableMetadata();
    $format = (string) $this->getSetting('date_format');
    if ($format === '') {
      $format = $this->renderer->storedDateFormat($order, $cacheability);
    }

    $whole = NULL;
    $shipments = [];
    $order_items = [];
    foreach ($items as $item) {
      if (!$item instanceof DeliveryPromiseItem || $item->isEmpty()) {
        continue;
      }
      match ($item->getScope()) {
        DeliveryPromiseItem::SCOPE_ORDER => $whole = $item,
        DeliveryPromiseItem::SCOPE_SHIPMENT => $shipments[(int) $item->getTargetId()] = $item,
        default => $order_items[(int) $item->getTargetId()] = $item,
      };
    }

    $parts = [];
    if ($this->getSetting('breakdown')) {
      $listed = $shipments !== [] ? $shipments : $order_items;
      if (count($listed) > 1 && !$this->allSame($listed)) {
        $labels = $shipments !== [] ? $this->shipmentLabels(array_keys($shipments), $cacheability) : $this->orderItemLabels($order);
        foreach ($listed as $id => $item) {
          $parts[$id] = ['promise' => $this->renderer->buildStored($item, $format, $labels[$id] ?? '')];
        }
      }
    }

    $element = [];
    if ($whole !== NULL) {
      $element = $this->renderer->buildStored($whole, $format);
      $element['#parts'] = $parts;
    }
    elseif ($parts !== []) {
      // No promise could be made for the whole order, but some parts had
      // one; show those.
      $element = [
        '#theme' => 'commerce_delivery_promise_stored',
        '#ship_text' => $this->t('No delivery date was promised for the whole order.'),
        '#parts' => $parts,
        '#scope' => DeliveryPromiseItem::SCOPE_ORDER,
      ];
    }
    if ($element === []) {
      return [];
    }
    $cacheability->applyTo($element);
    return [0 => $element];
  }

  /**
   * Returns whether stored promises all say the same.
   *
   * @param array<int, \Drupal\commerce_delivery_promise\Plugin\Field\FieldType\DeliveryPromiseItem> $items
   *   The promises.
   */
  protected function allSame(array $items): bool {
    $keys = [];
    foreach ($items as $item) {
      $keys[$item->get('ship_date')->getValue() . '|' . $item->get('delivery_earliest')->getValue() . '|' . $item->get('delivery_latest')->getValue()] = TRUE;
    }
    return count($keys) === 1;
  }

  /**
   * Returns shipment titles by ID.
   *
   * @param list<int> $ids
   *   Shipment IDs stored on one order, so few.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability.
   *
   * @return array<int, string>
   *   Titles.
   */
  protected function shipmentLabels(array $ids, CacheableMetadata $cacheability): array {
    if (!$this->entityTypeManager->hasDefinition('commerce_shipment')) {
      return [];
    }
    $labels = [];
    foreach ($this->entityTypeManager->getStorage('commerce_shipment')->loadMultiple($ids) as $id => $shipment) {
      $cacheability->addCacheableDependency($shipment);
      $labels[(int) $id] = (string) $shipment->label();
    }
    return $labels;
  }

  /**
   * Returns order item titles by ID.
   *
   * @return array<int, string>
   *   Titles.
   */
  protected function orderItemLabels(OrderInterface $order): array {
    $labels = [];
    foreach ($order->getItems() as $order_item) {
      $labels[(int) $order_item->id()] = (string) $order_item->label();
    }
    return $labels;
  }

}
