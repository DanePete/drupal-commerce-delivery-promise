<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise;

use Drupal\business_calendar\Exception\BusinessCalendarException;
use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_delivery_promise\Engine\TimelineAggregator;
use Drupal\commerce_delivery_promise\Engine\TimelineBuilder;
use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\commerce_delivery_promise\Event\PromiseAlterEvent;
use Drupal\commerce_delivery_promise\Event\PromiseInputsEvent;
use Drupal\commerce_delivery_promise\Model\PromiseContext;
use Drupal\commerce_delivery_promise\Model\PromiseInputs;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\commerce_delivery_promise\Plugin\Commerce\EntityTrait\LeadTime;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Calculates delivery promises from policies, calendars and lead times.
 *
 * Every promise is built per line, so that each line can have its own
 * warehouse, calendar and cutoff through PromiseInputsEvent, and wholes
 * (shipments, carts, orders) are combined from their lines' timelines.
 */
class DeliveryPromiseCalculator implements DeliveryPromiseCalculatorInterface {

  /**
   * The most segments a timeline holds, whatever the horizon.
   *
   * A calendar open seven days a week gives one segment a day; sixty covers
   * the longest horizon a policy allows.
   */
  protected const MAX_SEGMENTS = 60;

  /**
   * Calendar problems already logged in this request, to log each once.
   *
   * @var array<string, true>
   */
  protected array $logged = [];

  /**
   * Policies sorted by weight, loaded once per request.
   *
   * @var list<\Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface>|null
   */
  protected ?array $policies = NULL;

  /**
   * Constructs the calculator.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads policies, calendars and order items.
   * @param \Drupal\commerce_delivery_promise\Engine\TimelineBuilder $timelineBuilder
   *   Builds each line's timeline.
   * @param \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   Dispatches the inputs and alter events.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Supplies "now".
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The customer when none is given.
   * @param \Drupal\commerce_store\CurrentStoreInterface $currentStore
   *   The store when a product is sold in several.
   * @param \Psr\Log\LoggerInterface $logger
   *   Records calendars that cannot be used.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Supplies the site's time zone for a store that has none.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimelineBuilder $timelineBuilder,
    protected EventDispatcherInterface $eventDispatcher,
    protected TimeInterface $time,
    protected AccountInterface $currentUser,
    protected CurrentStoreInterface $currentStore,
    #[Autowire(service: 'logger.channel.commerce_delivery_promise')]
    protected LoggerInterface $logger,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function forPurchasable(PurchasableEntityInterface $entity, ?StoreInterface $store = NULL, string $quantity = '1', ?\DateTimeInterface $at = NULL, ?AccountInterface $customer = NULL, string $purpose = PromiseContext::PURPOSE_DISPLAY): PromiseResult {
    $cacheability = (new CacheableMetadata())->addCacheableDependency($entity);
    $store ??= $this->selectStore($entity, $cacheability);
    if ($store === NULL) {
      return $this->withoutPromise('purchasable', PromiseResult::REASON_NO_POLICY, $cacheability);
    }
    $context = new PromiseContext($store, $this->instant($at), $customer ?? $this->currentUser, $purpose, $entity, $quantity);
    $policy = $this->resolvePolicy($store);
    $cacheability->addCacheableDependency($store)->addCacheTags($this->policyListTags());
    if ($policy === NULL) {
      return $this->withoutPromise('purchasable', PromiseResult::REASON_NO_POLICY, $cacheability);
    }
    $result = $this->line('purchasable', $context, $policy, NULL, (string) $entity->label());
    $result->addCacheableDependency($cacheability);
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function forOrderItem(OrderItemInterface $order_item, ?\DateTimeInterface $at = NULL, string $purpose = PromiseContext::PURPOSE_DISPLAY): PromiseResult {
    $order = $order_item->getOrder();
    $store = $order?->getStore();
    $cacheability = (new CacheableMetadata())->addCacheableDependency($order_item)->addCacheTags($this->policyListTags());
    if ($order === NULL || $store === NULL) {
      return $this->withoutPromise('order_item', PromiseResult::REASON_NO_POLICY, $cacheability);
    }
    $policy = $this->resolvePolicy($store);
    $cacheability->addCacheableDependency($store);
    if ($policy === NULL) {
      return $this->withoutPromise('order_item', PromiseResult::REASON_NO_POLICY, $cacheability);
    }
    $context = new PromiseContext($store, $this->instant($at), $order->getCustomer(), $purpose, order: $order);
    $result = $this->itemLine($context, $policy, $order_item, (string) $order_item->getQuantity(), NULL);
    $result->addCacheableDependency($cacheability);
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function forOrder(OrderInterface $order, ?\DateTimeInterface $at = NULL, string $purpose = PromiseContext::PURPOSE_DISPLAY): PromiseResult {
    $store = $order->getStore();
    $cacheability = (new CacheableMetadata())->addCacheableDependency($order)->addCacheTags($this->policyListTags());
    if ($store === NULL) {
      return $this->withoutPromise('order', PromiseResult::REASON_NO_POLICY, $cacheability);
    }
    $policy = $this->resolvePolicy($store);
    $cacheability->addCacheableDependency($store);
    if ($policy === NULL) {
      return $this->withoutPromise('order', PromiseResult::REASON_NO_POLICY, $cacheability);
    }
    $context = new PromiseContext($store, $this->instant($at), $order->getCustomer(), $purpose, order: $order);

    $children = [];
    $shipments = $this->shipmentsOf($order);
    if ($shipments !== []) {
      foreach ($shipments as $shipment) {
        $children['shipment:' . $shipment->id()] = $this->shipmentResult($shipment, $context, $policy, NULL);
      }
    }
    else {
      foreach ($order->getItems() as $order_item) {
        $children['order_item:' . $order_item->id()] = $this->itemLine($context, $policy, $order_item, (string) $order_item->getQuantity(), NULL);
      }
    }
    $result = $this->combine('order', $children, $context, $policy);
    $result->addCacheableDependency($cacheability);
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function forShipment(EntityInterface $shipment, ?\DateTimeInterface $at = NULL, ?EntityInterface $shipping_method = NULL, string $purpose = PromiseContext::PURPOSE_DISPLAY): PromiseResult {
    if ($shipment->getEntityTypeId() !== 'commerce_shipment' || !method_exists($shipment, 'getOrder')) {
      throw new \InvalidArgumentException('Only commerce_shipment entities have shipment promises.');
    }
    $order = $shipment->getOrder();
    $store = $order instanceof OrderInterface ? $order->getStore() : NULL;
    $cacheability = (new CacheableMetadata())->addCacheableDependency($shipment)->addCacheTags($this->policyListTags());
    if (!$order instanceof OrderInterface || $store === NULL) {
      return $this->withoutPromise('shipment', PromiseResult::REASON_NO_POLICY, $cacheability);
    }
    $policy = $this->resolvePolicy($store);
    $cacheability->addCacheableDependency($store);
    if ($policy === NULL) {
      return $this->withoutPromise('shipment', PromiseResult::REASON_NO_POLICY, $cacheability);
    }
    $context = new PromiseContext($store, $this->instant($at), $order->getCustomer(), $purpose, order: $order);
    $result = $this->shipmentResult($shipment, $context, $policy, $shipping_method);
    $result->addCacheableDependency($cacheability);
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function simulate(PromisePolicyInterface $policy, StoreInterface $store, \DateTimeInterface $at, ?PurchasableEntityInterface $entity = NULL, string $quantity = '1', ?EntityInterface $shipping_method = NULL): PromiseResult {
    $context = new PromiseContext($store, $this->instant($at), $this->currentUser, PromiseContext::PURPOSE_SIMULATION, $entity, $quantity, shippingMethod: $shipping_method);
    return $this->line('purchasable', $context, $policy, $shipping_method?->uuid(), $entity !== NULL ? (string) $entity->label() : '');
  }

  /**
   * {@inheritdoc}
   */
  public function resolvePolicy(StoreInterface $store): ?PromisePolicyInterface {
    foreach ($this->policies() as $policy) {
      if ($policy->status() && $policy->appliesToStore($store)) {
        return $policy;
      }
    }
    return NULL;
  }

  /**
   * Returns every policy, sorted by weight then machine name.
   *
   * @return list<\Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface>
   *   The policies.
   */
  protected function policies(): array {
    if ($this->policies === NULL) {
      // Policies are configuration, a handful per site; loading them all is
      // bounded by what an administrator creates.
      $policies = array_filter(
        $this->entityTypeManager->getStorage('commerce_delivery_promise_policy')->loadMultiple(),
        static fn ($policy): bool => $policy instanceof PromisePolicyInterface,
      );
      usort($policies, static function (PromisePolicyInterface $a, PromisePolicyInterface $b): int {
        return $a->getWeight() <=> $b->getWeight() ?: strcmp((string) $a->id(), (string) $b->id());
      });
      $this->policies = $policies;
    }
    return $this->policies;
  }

  /**
   * Forgets the policies loaded in this request.
   *
   * The policy entity's save and delete call this, so a long-running process
   * such as a test or a queue worker sees changes.
   */
  public function resetPolicies(): void {
    $this->policies = NULL;
  }

  /**
   * Calculates the result for one order item line.
   */
  protected function itemLine(PromiseContext $context, PromisePolicyInterface $policy, OrderItemInterface $order_item, string $quantity, ?EntityInterface $shipping_method): PromiseResult {
    $purchasable = $order_item->getPurchasedEntity();
    $line_context = $context->forLine($purchasable, $quantity, $order_item);
    $result = $this->line('order_item', $line_context, $policy, $shipping_method?->uuid(), (string) $order_item->label());
    $result->addCacheableDependency($order_item);
    return $result;
  }

  /**
   * Calculates the result for a shipment, from its items.
   */
  protected function shipmentResult(EntityInterface $shipment, PromiseContext $context, PromisePolicyInterface $policy, ?EntityInterface $shipping_method): PromiseResult {
    $shipping_method ??= method_exists($shipment, 'getShippingMethod') ? $shipment->getShippingMethod() : NULL;
    $shipment_context = $context->forShipment($shipment, $shipping_method);
    $order_items = [];
    foreach ($context->order?->getItems() ?? [] as $order_item) {
      $order_items[(int) $order_item->id()] = $order_item;
    }
    $children = [];
    $items = method_exists($shipment, 'getItems') ? $shipment->getItems() : [];
    foreach ($items as $shipment_item) {
      $order_item = $order_items[(int) $shipment_item->getOrderItemId()] ?? NULL;
      if ($order_item === NULL) {
        // A shipment item whose order item is gone cannot be promised; it
        // also cannot be shipped, so it is left out rather than failing the
        // whole shipment.
        continue;
      }
      $children['order_item:' . $order_item->id()] = $this->itemLine($shipment_context, $policy, $order_item, (string) $shipment_item->getQuantity(), $shipping_method);
    }
    $label = method_exists($shipment, 'getTitle') ? (string) $shipment->getTitle() : (string) $shipment->label();
    $result = $this->combine('shipment', $children, $shipment_context, $policy, $label);
    $result->addCacheableDependency($shipment);
    if ($shipping_method !== NULL) {
      $result->addCacheableDependency($shipping_method);
    }
    return $result;
  }

  /**
   * Calculates one line's result: inputs, the inputs event, the timeline.
   */
  protected function line(string $subject, PromiseContext $context, PromisePolicyInterface $policy, ?string $shipping_method_uuid, string $label): PromiseResult {
    $cacheability = (new CacheableMetadata())->addCacheableDependency($policy);
    $entity = $context->purchasable;
    if ($entity !== NULL) {
      $cacheability->addCacheableDependency($entity);
      if (!$policy->appliesToPurchasable($entity)) {
        $result = new PromiseResult($subject, NULL, PromiseResult::REASON_EXCLUDED, $policy, label: $label);
        $result->addCacheableDependency($cacheability);
        return $result;
      }
    }

    try {
      $inputs = $policy->createInputs($this->storeTimezone($context->store), $shipping_method_uuid);
      if ($entity instanceof FieldableEntityInterface) {
        $this->applyLeadTimes($inputs, $entity);
      }
    }
    catch (\InvalidArgumentException $e) {
      // Values saved without validation, such as a cutoff of "2pm" from a
      // deploy or a lead time of 5000 days from an import, must not take
      // every product page with them.
      $this->logSettingsProblem($policy, $e);
      $result = new PromiseResult($subject, NULL, PromiseResult::REASON_SETTINGS, $policy, label: $label);
      $result->addCacheableDependency($cacheability);
      return $result;
    }
    $event = new PromiseInputsEvent($inputs, $context, $policy);
    try {
      $this->eventDispatcher->dispatch($event);
    }
    catch (\Throwable $e) {
      if ($context->purpose === PromiseContext::PURPOSE_PLACEMENT) {
        // Placement logs it and places the order without a promise.
        throw $e;
      }
      // A subscriber talking to an ERP that is down must not take a
      // product page with it: say nothing, once in the log.
      $this->logSubscriberProblem($e);
      $result = new PromiseResult($subject, NULL, PromiseResult::REASON_SUBSCRIBER, $policy, label: $label);
      $result->addCacheableDependency($cacheability);
      // What the subscriber added before it failed, such as a tag that fixing
      // its data invalidates.
      $result->addCacheableDependency($event);
      // Cacheability gathered so far, but only for a moment: the failure
      // is not a fact about the product.
      $result->mergeCacheMaxAge(60);
      return $result;
    }
    $cacheability->addCacheableDependency($event);

    if (!$inputs->isPromisable()) {
      $result = new PromiseResult($subject, NULL, $inputs->getUnpromisableReason(), $policy, $inputs, label: $label);
    }
    else {
      $this->addCalendarCacheability($inputs, $cacheability);
      try {
        $horizon = (int) $policy->getDisplaySetting('horizon_days');
        $timeline = $this->timelineBuilder->build($inputs, $context->at, $horizon, static::MAX_SEGMENTS);
        $result = new PromiseResult($subject, $timeline, NULL, $policy, $inputs, label: $label);
      }
      catch (BusinessCalendarException | \OutOfRangeException | \RuntimeException $e) {
        $this->logCalendarProblem($inputs, $e);
        $result = new PromiseResult($subject, NULL, PromiseResult::REASON_CALENDAR, $policy, $inputs, label: $label);
      }
    }
    $result->addCacheableDependency($cacheability);
    $this->alter($result, $context);
    return $result;
  }

  /**
   * Lets subscribers alter a result; a failure leaves it as it was.
   */
  protected function alter(PromiseResult $result, PromiseContext $context): void {
    try {
      $this->eventDispatcher->dispatch(new PromiseAlterEvent($result, $context));
    }
    catch (\Throwable $e) {
      if ($context->purpose === PromiseContext::PURPOSE_PLACEMENT) {
        throw $e;
      }
      $this->logSubscriberProblem($e);
    }
  }

  /**
   * Combines the results of the parts of a whole.
   *
   * @param string $subject
   *   The subject, shipment or order.
   * @param array<string, \Drupal\commerce_delivery_promise\Model\PromiseResult> $children
   *   The parts' results.
   * @param \Drupal\commerce_delivery_promise\Model\PromiseContext $context
   *   The context of the whole.
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   * @param string $label
   *   The whole's label.
   */
  protected function combine(string $subject, array $children, PromiseContext $context, PromisePolicyInterface $policy, string $label = ''): PromiseResult {
    $timelines = [];
    $reason = NULL;
    $cacheability = (new CacheableMetadata())->addCacheableDependency($policy);
    foreach ($children as $child) {
      $cacheability->addCacheableDependency($child);
      if ($child->getReason() === PromiseResult::REASON_EXCLUDED) {
        continue;
      }
      $timeline = $child->getTimeline();
      if ($timeline === NULL) {
        // A whole is promised only when every part is: a date that ignores
        // one item is a promise the store cannot keep.
        $reason = PromiseResult::REASON_INCOMPLETE;
        continue;
      }
      $timelines[] = $timeline;
    }
    if ($reason === NULL && $timelines === []) {
      $reason = PromiseResult::REASON_EMPTY;
    }
    $timeline = $reason === NULL ? TimelineAggregator::combine($timelines, $this->storeTimezone($context->store)) : NULL;
    $result = new PromiseResult($subject, $timeline, $reason, $policy, NULL, $children, $label);
    $result->addCacheableDependency($cacheability);
    $this->alter($result, $context);
    return $result;
  }

  /**
   * Applies a purchasable entity's lead time fields to its inputs.
   */
  protected function applyLeadTimes(PromiseInputs $inputs, FieldableEntityInterface $entity): void {
    if ($entity->hasField(LeadTime::LEAD_FIELD) && !$entity->get(LeadTime::LEAD_FIELD)->isEmpty()) {
      $inputs->setLeadDays(max(0, (int) $entity->get(LeadTime::LEAD_FIELD)->value));
    }
    if ($entity->hasField(LeadTime::BACKORDER_FIELD) && !$entity->get(LeadTime::BACKORDER_FIELD)->isEmpty()) {
      $inputs->setBackorderDays(max(0, (int) $entity->get(LeadTime::BACKORDER_FIELD)->value));
    }
  }

  /**
   * Adds the calendars a line uses to its cacheability.
   */
  protected function addCalendarCacheability(PromiseInputs $inputs, CacheableMetadata $cacheability): void {
    $ids = array_unique([$inputs->getCalendarId(), $inputs->getEffectiveTransitCalendarId()]);
    $calendars = $this->entityTypeManager->getStorage('business_calendar')->loadMultiple($ids);
    foreach ($ids as $id) {
      if (isset($calendars[$id])) {
        $cacheability->addCacheableDependency($calendars[$id]);
      }
      else {
        // Creating the missing calendar must refresh what was rendered
        // without it.
        $cacheability->addCacheTags(['config:business_calendar_list']);
      }
    }
  }

  /**
   * Logs a calendar problem once per request.
   */
  protected function logCalendarProblem(PromiseInputs $inputs, \Throwable $e): void {
    $key = $inputs->getCalendarId() . '|' . $inputs->getEffectiveTransitCalendarId() . '|' . get_class($e);
    if (isset($this->logged[$key])) {
      return;
    }
    $this->logged[$key] = TRUE;
    $this->logger->warning('No delivery promise could be calculated with business calendar %calendar (transit calendar %transit): @message', [
      '%calendar' => $inputs->getCalendarId(),
      '%transit' => $inputs->getEffectiveTransitCalendarId(),
      '@message' => $e->getMessage(),
    ]);
  }

  /**
   * Logs settings that are out of range once per request.
   */
  protected function logSettingsProblem(PromisePolicyInterface $policy, \Throwable $e): void {
    $key = 'settings|' . $policy->id() . '|' . $e->getMessage();
    if (isset($this->logged[$key])) {
      return;
    }
    $this->logged[$key] = TRUE;
    $this->logger->warning('A delivery promise was withheld because a setting of policy %policy or a lead time is out of range: @message', [
      '%policy' => (string) $policy->id(),
      '@message' => $e->getMessage(),
    ]);
  }

  /**
   * Logs an event subscriber's failure once per request.
   */
  protected function logSubscriberProblem(\Throwable $e): void {
    $key = 'subscriber|' . get_class($e) . '|' . $e->getMessage();
    if (isset($this->logged[$key])) {
      return;
    }
    $this->logged[$key] = TRUE;
    $this->logger->error('A delivery promise was withheld because an event subscriber failed: @class: @message', [
      '@class' => get_class($e),
      '@message' => $e->getMessage(),
    ]);
  }

  /**
   * Picks the store a purchasable entity is bought from.
   */
  protected function selectStore(PurchasableEntityInterface $entity, CacheableMetadata $cacheability): ?StoreInterface {
    $stores = array_values(array_filter($entity->getStores(), static fn ($store): bool => $store instanceof StoreInterface));
    if (count($stores) === 1) {
      return $stores[0];
    }
    $cacheability->addCacheContexts(['store']);
    $current = $this->currentStore->getStore();
    if ($current === NULL) {
      return NULL;
    }
    foreach ($stores as $store) {
      if ($store->id() == $current->id()) {
        return $store;
      }
    }
    return NULL;
  }

  /**
   * Returns the shipments of an order, when Commerce Shipping gave it any.
   *
   * @return list<\Drupal\Core\Entity\EntityInterface>
   *   The shipments.
   */
  protected function shipmentsOf(OrderInterface $order): array {
    if (!$order->hasField('shipments') || $order->get('shipments')->isEmpty()) {
      return [];
    }
    $shipments = [];
    foreach ($order->get('shipments')->referencedEntities() as $shipment) {
      if ($shipment instanceof EntityInterface && $shipment->getEntityTypeId() === 'commerce_shipment') {
        $shipments[] = $shipment;
      }
    }
    return $shipments;
  }

  /**
   * {@inheritdoc}
   */
  public function storeTimezone(StoreInterface $store): \DateTimeZone {
    try {
      return new \DateTimeZone((string) $store->getTimezone());
    }
    catch (\Exception) {
      // The site's zone, not date_default_timezone_get(), which Drupal sets
      // to the current user's.
      return new \DateTimeZone($this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC');
    }
  }

  /**
   * Returns the instant to calculate for.
   */
  protected function instant(?\DateTimeInterface $at): \DateTimeImmutable {
    if ($at !== NULL) {
      return \DateTimeImmutable::createFromInterface($at);
    }
    return new \DateTimeImmutable('@' . $this->time->getCurrentTime());
  }

  /**
   * Builds a result without a promise.
   */
  protected function withoutPromise(string $subject, string $reason, CacheableMetadata $cacheability): PromiseResult {
    $result = new PromiseResult($subject, NULL, $reason);
    $result->addCacheableDependency($cacheability);
    return $result;
  }

  /**
   * Returns the cache tags that change when policies are added or removed.
   *
   * @return list<string>
   *   The tags.
   */
  protected function policyListTags(): array {
    return array_values($this->entityTypeManager->getDefinition('commerce_delivery_promise_policy')?->getListCacheTags() ?? []);
  }

}
