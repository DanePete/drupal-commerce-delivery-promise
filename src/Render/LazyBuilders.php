<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Render;

use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * Lazy builders for promises on cacheable pages.
 *
 * A product page is cached for a long time; its promise changes at every
 * cutoff. Rendering the promise as a placeholder keeps the max-age of the
 * cutoff on the promise alone: the dynamic page cache keeps the page and
 * fills in the promise, which has its own render cache entry that expires
 * at the cutoff.
 */
final class LazyBuilders implements TrustedCallbackInterface {

  /**
   * Constructs the lazy builders.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads the purchasable entity.
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   Picks the translation in the page language.
   * @param \Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface $calculator
   *   Calculates the promise.
   * @param \Drupal\commerce_delivery_promise\Render\PromiseRenderer $renderer
   *   Builds its render array.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityRepositoryInterface $entityRepository,
    protected DeliveryPromiseCalculatorInterface $calculator,
    protected PromiseRenderer $renderer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['purchasable'];
  }

  /**
   * Builds the promise for a purchasable entity.
   *
   * @param string $entity_type_id
   *   The entity type, usually commerce_product_variation.
   * @param int|string $entity_id
   *   The entity ID.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function purchasable(string $entity_type_id, int|string $entity_id): array {
    $entity = $this->entityTypeManager->getStorage($entity_type_id)->load($entity_id);
    if (!$entity instanceof PurchasableEntityInterface) {
      return [];
    }
    $entity = $this->entityRepository->getTranslationFromContext($entity);
    assert($entity instanceof PurchasableEntityInterface);
    return $this->renderer->build($this->calculator->forPurchasable($entity), (string) $entity->label());
  }

}
