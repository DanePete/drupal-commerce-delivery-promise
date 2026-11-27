<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Plugin\Commerce\EntityTrait;

use Drupal\commerce\Attribute\CommerceEntityTrait;
use Drupal\commerce\Plugin\Commerce\EntityTrait\EntityTraitBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\entity\BundleFieldDefinition;

/**
 * Gives product variations a lead time and a backorder lead time.
 *
 * Commerce's entity traits are the way a product variation type opts into
 * fields that a module understands, as Commerce Shipping does for weight:
 * tick "Delivery lead time" on the variation type and its variations get the
 * two fields below. Variation types without it promise with the policy's
 * handling time alone.
 */
#[CommerceEntityTrait(
  id: 'commerce_delivery_promise_lead_time',
  label: new TranslatableMarkup('Delivery lead time'),
  entity_types: ['commerce_product_variation'],
)]
class LeadTime extends EntityTraitBase {

  /**
   * The trait's plugin ID.
   */
  public const ID = 'commerce_delivery_promise_lead_time';

  /**
   * The field with the business days an item always adds before it ships.
   */
  public const LEAD_FIELD = 'delivery_lead_time';

  /**
   * The field with the business days a backordered item adds.
   */
  public const BACKORDER_FIELD = 'delivery_backorder_lead_time';

  /**
   * {@inheritdoc}
   */
  public function buildFieldDefinitions(): array {
    $fields = [];
    $fields[self::LEAD_FIELD] = BundleFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Lead time'))
      ->setDescription(new TranslatableMarkup('Business days this item adds before it ships, for example when it is made to order. Leave empty for none.'))
      ->setSetting('unsigned', TRUE)
      ->setSetting('min', 0)
      ->setSetting('max', 365)
      ->setDisplayOptions('form', [
        'type' => 'number',
        'weight' => 92,
      ]);
    $fields[self::BACKORDER_FIELD] = BundleFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Backorder lead time'))
      ->setDescription(new TranslatableMarkup("Business days this item adds when it is out of stock. Leave empty to use the delivery promise policy's backorder lead time."))
      ->setSetting('unsigned', TRUE)
      ->setSetting('min', 0)
      ->setSetting('max', 365)
      ->setDisplayOptions('form', [
        'type' => 'number',
        'weight' => 93,
      ]);
    return $fields;
  }

}
