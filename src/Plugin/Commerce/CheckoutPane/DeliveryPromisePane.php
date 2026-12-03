<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Plugin\Commerce\CheckoutPane;

use Drupal\commerce_checkout\Attribute\CommerceCheckoutPane;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowInterface;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutPane\CheckoutPaneBase;
use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\commerce_delivery_promise\Render\PromiseRenderer;
use Drupal\commerce_delivery_promise\Model\PromiseResult;
use Drupal\commerce_delivery_promise\StoredPromises;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows when the order ships and arrives, per shipment, during checkout.
 *
 * On the review step by default, where the shipping method is chosen and
 * the promise is what the customer will get if they place the order now.
 * The countdown keeps counting while they read, and announces the new
 * promise if the cutoff passes before they finish. With Commerce Shipping
 * each shipment is promised with its own shipping method's transit time.
 *
 * The page is built for the request and never cached, so its countdown
 * counts from the server's time and not the visitor's clock. The server also
 * checks the promise again when the step is submitted: a customer who was
 * shown "ships today" and submits after the cutoff is told the promise has
 * changed, and sees the new one, before the order is placed with it. A
 * visitor's clock, a stalled tab or a script that did not run cannot place
 * an order under a promise that was no longer true.
 */
#[CommerceCheckoutPane(
  id: 'commerce_delivery_promise',
  label: new TranslatableMarkup('Delivery promise'),
  display_label: new TranslatableMarkup('Delivery'),
  admin_description: new TranslatableMarkup('When the order ships and arrives, for each shipment, with a countdown to the cutoff.'),
  default_step: 'review',
  wrapper_element: 'fieldset',
)]
class DeliveryPromisePane extends CheckoutPaneBase {

  /**
   * Calculates the promise.
   */
  protected DeliveryPromiseCalculatorInterface $calculator;

  /**
   * Renders it.
   */
  protected PromiseRenderer $renderer;

  /**
   * The current route, which says which checkout step is being shown.
   */
  protected RouteMatchInterface $routeMatch;

  /**
   * The order's promise, calculated once per request.
   */
  protected ?PromiseResult $result = NULL;

  /**
   * The summary, built once per request.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $summary = NULL;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The pane configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowInterface|null $checkout_flow
   *   The checkout flow.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition, ?CheckoutFlowInterface $checkout_flow = NULL): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition, $checkout_flow);
    $instance->calculator = $container->get('commerce_delivery_promise.calculator');
    $instance->renderer = $container->get('commerce_delivery_promise.renderer');
    $instance->routeMatch = $container->get('current_route_match');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return [
      'breakdown' => TRUE,
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationSummary(): string {
    $summary = parent::buildConfigurationSummary();
    $line = $this->configuration['breakdown']
      ? $this->t('Lists each shipment or item when their promises differ: Yes')
      : $this->t('Lists each shipment or item when their promises differ: No');
    return $summary === '' ? (string) $line : $summary . '<br>' . $line;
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
   *   The configuration form.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildConfigurationForm($form, $form_state);
    $form['breakdown'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('List each shipment or item when their promises differ'),
      '#default_value' => (bool) $this->configuration['breakdown'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    parent::submitConfigurationForm($form, $form_state);
    if (!$form_state->getErrors()) {
      $values = $form_state->getValue($form['#parents']);
      $this->configuration['breakdown'] = !empty($values['breakdown']);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function isVisible(): bool {
    if (!$this->order->hasItems()) {
      return FALSE;
    }
    // Commerce asks every pane on every step to decide which steps to list
    // in the progress bar. Only the step that shows the pane needs the
    // promise, and the other steps list the review step whatever it says, so
    // nothing is calculated for them. The result is kept for buildPaneForm().
    $requested = $this->routeMatch->getParameter('step');
    if (is_string($requested) && $requested !== $this->getStepId()) {
      return TRUE;
    }
    return isset($this->summary()['#theme']);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $pane_form
   *   The pane form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed> $complete_form
   *   The complete form.
   *
   * @return array<string, mixed>
   *   The pane form.
   */
  public function buildPaneForm(array $pane_form, FormStateInterface $form_state, array &$complete_form): array {
    $pane_form['promise'] = $this->summary();
    // What the customer is shown, to compare with when they submit. A
    // #value, so that it is the server's at every build and the posted one
    // is only read, in validatePaneForm().
    $pane_form['shown'] = [
      '#type' => 'hidden',
      '#value' => $this->signature(),
    ];
    return $pane_form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $pane_form
   *   The pane form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<mixed> $complete_form
   *   The complete form.
   */
  public function validatePaneForm(array &$pane_form, FormStateInterface $form_state, array &$complete_form): void {
    $shown = NestedArray::getValue($form_state->getUserInput(), array_merge($pane_form['#parents'] ?? [], ['shown']));
    $now = $this->signature();
    if (is_string($shown) && $shown !== '' && $now !== '' && $shown !== $now) {
      $form_state->setError($pane_form, $this->t('The delivery estimate changed while you were checking out, because a cutoff passed. The estimate below is the one that applies now. Review it, then complete your order again.'));
    }
  }

  /**
   * {@inheritdoc}
   *
   * Remembers the promise the customer accepted. The order may be placed in
   * a later request (the payment step, or an offsite gateway's return), after
   * a cutoff has passed; OrderPlacementSubscriber then tells the customer
   * that the promise stored with the order is not this one.
   *
   * @param array<mixed> $pane_form
   *   The pane form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<mixed> $complete_form
   *   The complete form.
   */
  public function submitPaneForm(array &$pane_form, FormStateInterface $form_state, array &$complete_form): void {
    $signature = $this->signature();
    if ($signature === '') {
      $this->order->unsetData(StoredPromises::SHOWN_KEY);
      return;
    }
    $this->order->setData(StoredPromises::SHOWN_KEY, $signature);
  }

  /**
   * Describes the order's current promise in one string, for comparison.
   *
   * @return string
   *   The ship date, delivery window and backorder flag of the order and,
   *   when the pane lists them, of each of its parts, or an empty string
   *   when there is no promise.
   */
  protected function signature(): string {
    return $this->configuration['breakdown']
      ? StoredPromises::resultSignature($this->result())
      : StoredPromises::signature($this->result()->getTimeline()?->current());
  }

  /**
   * Calculates the order's promise once per pane.
   */
  protected function result(): PromiseResult {
    $this->result ??= $this->calculator->forOrder($this->order);
    return $this->result;
  }

  /**
   * Builds the order's promise once per pane.
   *
   * @return array<string, mixed>
   *   The summary render array; without #theme when there is nothing to
   *   show.
   */
  protected function summary(): array {
    $this->summary ??= $this->renderer->buildSummary($this->result(), (bool) $this->configuration['breakdown'], TRUE);
    return $this->summary;
  }

}
