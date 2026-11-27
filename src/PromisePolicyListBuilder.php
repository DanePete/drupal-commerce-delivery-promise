<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise;

use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\commerce_delivery_promise\Form\PromisePolicyForm;
use Drupal\Core\Config\Entity\DraggableListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists delivery promise policies in the order they are tried.
 *
 * The first enabled policy that applies to a store wins, so the list is
 * draggable, and each row says which stores it covers.
 */
class PromisePolicyListBuilder extends DraggableListBuilder {

  /**
   * Loads stores and calendars for their names.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Store labels keyed by UUID, loaded once for the whole list.
   *
   * @var array<string, string>|null
   */
  protected ?array $storeLabels = NULL;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = new static($entity_type, $container->get('entity_type.manager')->getStorage($entity_type->id()));
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * Constructs the list builder.
   */
  public function __construct(EntityTypeInterface $entity_type, EntityStorageInterface $storage) {
    parent::__construct($entity_type, $storage);
    $this->limit = FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_delivery_promise_policy_list';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The header.
   */
  public function buildHeader(): array {
    $header = [];
    $header['label'] = $this->t('Policy');
    $header['stores'] = $this->t('Stores');
    $header['schedule'] = $this->t('Calendar and cutoff');
    $header['status'] = $this->t('Status');
    return $header + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The row.
   */
  public function buildRow(EntityInterface $entity): array {
    assert($entity instanceof PromisePolicyInterface);
    $row = [];
    $row['label'] = $entity->label();
    $row['stores']['#plain_text'] = $this->storesText($entity);
    $calendar = $this->entityTypeManager->getStorage('business_calendar')->load($entity->getCalendarId());
    $row['schedule']['#markup'] = $this->t('@calendar, @cutoff', [
      '@calendar' => $calendar?->label() ?? $entity->getCalendarId(),
      '@cutoff' => $entity->getCutoff(),
    ]);
    $row['status']['#markup'] = $entity->status() ? $this->t('Enabled') : $this->t('Disabled');
    return $row + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    // Five columns do not fit a phone; the table scrolls on its own instead
    // of making the whole page scroll sideways.
    $form[$this->entitiesKey]['#prefix'] = PromisePolicyForm::scrollRegionStart($this->t('Delivery promise policies'));
    $form[$this->entitiesKey]['#suffix'] = '</div>';
    $form['#attached']['library'][] = 'commerce_delivery_promise/admin';
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function render(): array {
    $build = parent::render();
    $build['table']['#empty'] = $this->t('There are no delivery promise policies yet, so no promises are shown. Add one to start.');
    return $build;
  }

  /**
   * Describes the stores a policy applies to.
   */
  protected function storesText(PromisePolicyInterface $policy): string {
    $uuids = $policy->getStoreUuids();
    if ($uuids === []) {
      return (string) $this->t('Every store');
    }
    if ($this->storeLabels === NULL) {
      $this->storeLabels = [];
      $wanted = [];
      foreach ($this->storage->loadMultiple() as $other) {
        if ($other instanceof PromisePolicyInterface) {
          $wanted = array_merge($wanted, $other->getStoreUuids());
        }
      }
      if ($wanted !== []) {
        $stores = $this->entityTypeManager->getStorage('commerce_store')->loadByProperties(['uuid' => array_unique($wanted)]);
        foreach ($stores as $store) {
          $this->storeLabels[(string) $store->uuid()] = (string) $store->label();
        }
      }
    }
    $names = array_map(fn (string $uuid): string => $this->storeLabels[$uuid] ?? (string) $this->t('missing store'), $uuids);
    return implode(', ', $names);
  }

}
