<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Form;

use Drupal\business_calendar\Model\CalendarDate;
use Drupal\commerce\EntityUuidMapperInterface;
use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface;
use Drupal\commerce_delivery_promise\Entity\PromisePolicy;
use Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface;
use Drupal\commerce_delivery_promise\Model\PromiseInputs;
use Drupal\commerce_delivery_promise\Model\PromiseSegment;
use Drupal\commerce_delivery_promise\Render\PromiseRenderer;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\AnnounceCommand;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds and edits delivery promise policies, with a live preview.
 *
 * The preview answers the question an administrator actually has: "if a
 * customer of this store ordered at this date and time, what would they be
 * told?" It is calculated from the settings as entered, before saving, and
 * lists the next several deadlines so a holiday or a weekend shows.
 */
class PromisePolicyForm extends EntityForm {

  /**
   * The HTML ID of the preview, replaced by AJAX.
   */
  protected const PREVIEW_ID = 'delivery-promise-preview';

  /**
   * The most shipping methods listed with their own transit time.
   */
  protected const MAX_SHIPPING_METHODS = 100;

  /**
   * The most deadlines the preview lists.
   */
  protected const PREVIEW_ROWS = 7;

  /**
   * The most stores offered as checkboxes; more get an autocomplete.
   */
  protected const MAX_STORE_CHECKBOXES = 30;

  /**
   * The calculator, for the preview.
   */
  protected DeliveryPromiseCalculatorInterface $calculator;

  /**
   * The renderer, for the preview's dates.
   */
  protected PromiseRenderer $renderer;

  /**
   * Formats the preview's deadlines.
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * Supplies the preview's default date.
   */
  protected TimeInterface $time;

  /**
   * Maps store and shipping method IDs to and from UUIDs.
   */
  protected EntityUuidMapperInterface $uuidMapper;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->calculator = $container->get('commerce_delivery_promise.calculator');
    $instance->renderer = $container->get('commerce_delivery_promise.renderer');
    $instance->dateFormatter = $container->get('date.formatter');
    $instance->time = $container->get('datetime.time');
    $instance->uuidMapper = $container->get('commerce.entity_uuid_mapper');
    return $instance;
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
   *   The form.
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $policy = $this->getPolicy();
    $form['#attached']['library'][] = 'commerce_delivery_promise/admin';
    $form['#attributes']['class'][] = 'delivery-promise-policy-form';

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name'),
      '#description' => $this->t('For administrators, such as "Main warehouse".'),
      '#default_value' => $policy->label(),
      '#required' => TRUE,
      '#maxlength' => 255,
    ];
    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $policy->id(),
      '#machine_name' => ['exists' => [PromisePolicy::class, 'load']],
      '#disabled' => !$policy->isNew(),
    ];
    $form['status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#description' => $this->t('Disabled policies are skipped; the next one that applies is used.'),
      '#default_value' => $policy->status(),
    ];

    $this->buildScope($form, $policy);
    $this->buildSchedule($form, $policy);
    $this->buildTransit($form, $policy);
    $this->buildDisplay($form, $policy);
    $this->buildPreview($form, $form_state, $policy);
    return $form;
  }

  /**
   * Adds the stores and product types the policy applies to.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   */
  protected function buildScope(array &$form, PromisePolicyInterface $policy): void {
    $form['scope'] = [
      '#type' => 'details',
      '#title' => $this->t('Applies to'),
      '#open' => TRUE,
    ];
    $store_ids = $this->uuidMapper->mapToIds('commerce_store', $policy->getStoreUuids());
    $form['scope']['store_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Stores'),
      '#options' => [
        'all' => $this->t('Every store'),
        'selected' => $this->t('Selected stores'),
      ],
      '#default_value' => $policy->getStoreUuids() === [] ? 'all' : 'selected',
      '#parents' => ['store_mode'],
    ];
    // Store names are public, so every store is offered, without the store
    // administration permission. Past thirty stores the checkboxes give way
    // to an autocomplete, as Commerce's own store fields do.
    $stores = $this->storeOptions(self::MAX_STORE_CHECKBOXES + 1);
    $form['scope']['stores'] = [
      '#title' => $this->t('Selected stores'),
      '#parents' => ['stores'],
      '#states' => [
        'visible' => [':input[name="store_mode"]' => ['value' => 'selected']],
      ],
    ];
    if (count($stores) <= self::MAX_STORE_CHECKBOXES) {
      $form['scope']['stores'] += [
        '#type' => 'checkboxes',
        '#options' => $stores,
        '#default_value' => array_values($store_ids),
      ];
    }
    else {
      $form['scope']['stores'] += [
        '#type' => 'entity_autocomplete',
        '#target_type' => 'commerce_store',
        '#tags' => TRUE,
        '#default_value' => $this->entityTypeManager->getStorage('commerce_store')->loadMultiple(array_values($store_ids)),
        '#maxlength' => 2048,
      ];
    }
    $types = [];
    foreach ($this->entityTypeManager->getStorage('commerce_product_variation_type')->loadMultiple() as $type) {
      $types[(string) $type->id()] = (string) $type->label();
    }
    $form['scope']['variation_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Product variation types'),
      '#description' => $this->t('Products of other types get no promise, and carts skip them, such as gift cards or downloads. Tick none to promise every type.'),
      '#options' => $types,
      '#default_value' => $policy->getVariationTypes(),
      '#parents' => ['variation_types'],
      '#access' => $types !== [],
    ];
  }

  /**
   * Adds the calendar, cutoff and processing times.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   */
  protected function buildSchedule(array &$form, PromisePolicyInterface $policy): void {
    $calendars = $this->calendarOptions();
    $calendar_link = Url::fromRoute('entity.business_calendar.collection')->toString();
    $form['schedule'] = [
      '#type' => 'details',
      '#title' => $this->t('Orders and handling'),
      '#open' => TRUE,
    ];
    $form['schedule']['calendar'] = [
      '#type' => 'select',
      '#title' => $this->t('Business calendar'),
      '#description' => $calendars === []
        ? $this->t('There are no business calendars yet. <a href=":url">Add or import one</a> first: it says which days orders are processed and shipped.', [':url' => $calendar_link])
        : $this->t('The days orders are processed and shipped, with their holidays. <a href=":url">Manage business calendars</a>.', [':url' => $calendar_link]),
      '#options' => $calendars,
      '#empty_option' => $this->t('- Select -'),
      '#default_value' => $policy->getCalendarId(),
      '#required' => TRUE,
      '#parents' => ['calendar'],
    ];
    $form['schedule']['cutoff'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Order cutoff'),
      '#description' => $this->t("Orders placed before this time on a business day are handled that day. Use the 24-hour clock in the store's time zone, such as 14:00; 24:00 means the end of the day."),
      '#default_value' => $policy->getCutoff(),
      '#size' => 6,
      '#maxlength' => 5,
      '#required' => TRUE,
      '#attributes' => ['inputmode' => 'numeric', 'autocomplete' => 'off'],
      '#parents' => ['cutoff'],
    ];
    $form['schedule']['clamp_to_closing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Never later than the calendar closes'),
      '#description' => $this->t('On a day the calendar closes before the cutoff, such as a short Christmas Eve, the cutoff moves to the closing time.'),
      '#default_value' => $policy->isClampedToClosing(),
      '#parents' => ['clamp_to_closing'],
    ];
    $form['schedule']['handling_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Handling time'),
      '#field_suffix' => $this->t('business days'),
      '#description' => $this->t('Business days between receiving an order and shipping it. 0 ships the same day.'),
      '#default_value' => $policy->getHandlingDays(),
      '#min' => 0,
      '#max' => PromisePolicyInterface::MAX_CONFIGURED_DAYS,
      '#required' => TRUE,
      '#parents' => ['handling_days'],
    ];
    $form['schedule']['backorder_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Backorder lead time'),
      '#field_suffix' => $this->t('business days'),
      '#description' => $this->t('Business days a backordered item adds when its product has no backorder lead time of its own. Leave empty to promise backordered items no date. Needs Commerce Stock to know what is backordered.'),
      '#default_value' => $policy->getBackorderDays(),
      '#min' => 0,
      '#max' => PromisePolicyInterface::MAX_CONFIGURED_DAYS,
      '#parents' => ['backorder_days'],
    ];
  }

  /**
   * Adds the transit times.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   */
  protected function buildTransit(array &$form, PromisePolicyInterface $policy): void {
    $transit = $policy->getTransit();
    $calendars = $this->calendarOptions();
    $form['transit'] = [
      '#type' => 'details',
      '#title' => $this->t('Transit'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#attributes' => ['class' => ['delivery-promise-transit']],
    ];
    $form['transit']['calendar'] = [
      '#type' => 'select',
      '#title' => $this->t('Transit calendar'),
      '#description' => $this->t('The days carriers deliver on, if they differ from the business calendar.'),
      '#options' => $calendars,
      '#empty_option' => $this->t('The business calendar'),
      '#empty_value' => '',
      '#default_value' => $transit['calendar'] ?? '',
    ];
    $form['transit']['range'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Transit time'),
      '#description' => $this->t('Business days from shipping to delivery. Leave both empty to promise a ship date only.'),
      '#parents' => ['transit'],
    ];
    $form['transit']['range']['min'] = [
      '#type' => 'number',
      '#title' => $this->t('Fewest'),
      '#field_suffix' => $this->t('business days'),
      '#default_value' => $transit['min'],
      '#min' => 0,
      '#max' => PromisePolicyInterface::MAX_CONFIGURED_DAYS,
    ];
    $form['transit']['range']['max'] = [
      '#type' => 'number',
      '#title' => $this->t('Most'),
      '#field_suffix' => $this->t('business days'),
      '#default_value' => $transit['max'],
      '#min' => 0,
      '#max' => PromisePolicyInterface::MAX_CONFIGURED_DAYS,
    ];

    $methods = $this->shippingMethods();
    if ($methods === NULL) {
      return;
    }
    $form['shipping_methods'] = [
      '#type' => 'table',
      '#caption' => $this->t('Transit time by shipping method'),
      '#header' => [
        $this->t('Shipping method'),
        $this->t('Fewest business days'),
        $this->t('Most business days'),
        $this->t('Transit calendar'),
      ],
      '#empty' => $this->t('There are no shipping methods yet.'),
      '#tree' => TRUE,
      '#attributes' => ['class' => ['delivery-promise-transit']],
      '#prefix' => $this->scrollRegionStart($this->t('Transit time by shipping method')),
      '#suffix' => '</div>',
    ];
    foreach ($methods as $uuid => $label) {
      $row = $policy->getShippingMethodTransit($uuid);
      $form['shipping_methods'][$uuid] = [
        'label' => ['#plain_text' => $label],
        'min' => [
          '#type' => 'number',
          '#title' => $this->t('Fewest business days for @method', ['@method' => $label]),
          '#title_display' => 'invisible',
          '#default_value' => $row['min'] ?? NULL,
          '#min' => 0,
          '#max' => PromisePolicyInterface::MAX_CONFIGURED_DAYS,
        ],
        'max' => [
          '#type' => 'number',
          '#title' => $this->t('Most business days for @method', ['@method' => $label]),
          '#title_display' => 'invisible',
          '#default_value' => $row['max'] ?? NULL,
          '#min' => 0,
          '#max' => PromisePolicyInterface::MAX_CONFIGURED_DAYS,
        ],
        'calendar' => [
          '#type' => 'select',
          '#title' => $this->t('Transit calendar for @method', ['@method' => $label]),
          '#title_display' => 'invisible',
          '#options' => $calendars,
          '#empty_option' => $this->t('The transit calendar'),
          '#empty_value' => '',
          '#default_value' => $row['calendar'] ?? '',
        ],
      ];
    }
    $form['shipping_methods_help'] = [
      '#type' => 'item',
      '#description' => $this->t('Leave a method empty to use the transit time above.') . (count($methods) >= self::MAX_SHIPPING_METHODS ? ' ' . $this->t('Only the first @count shipping methods are listed; set the others in configuration.', ['@count' => self::MAX_SHIPPING_METHODS]) : ''),
    ];
  }

  /**
   * Adds the display settings.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   */
  protected function buildDisplay(array &$form, PromisePolicyInterface $policy): void {
    $now = $this->time->getCurrentTime();
    $form['display'] = [
      '#type' => 'details',
      '#title' => $this->t('Display'),
      '#open' => FALSE,
      '#tree' => TRUE,
    ];
    $form['display']['countdown_hours'] = [
      '#type' => 'number',
      '#title' => $this->t('Show the countdown'),
      '#field_prefix' => $this->t('when the cutoff is'),
      '#field_suffix' => $this->t('hours away or less'),
      '#description' => $this->t('Further away, the promise says only when the order ships. 0 never shows a countdown.'),
      '#default_value' => $policy->getDisplaySetting('countdown_hours'),
      '#min' => 0,
      '#max' => 168,
      '#required' => TRUE,
    ];
    $form['display']['horizon_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Upcoming cutoffs on each page'),
      '#field_suffix' => $this->t('days'),
      '#description' => $this->t('How far ahead each page carries cutoffs, so that the countdown stays right on a cached page. A cached page is refreshed before they run out.'),
      '#default_value' => $policy->getDisplaySetting('horizon_days'),
      '#min' => 1,
      '#max' => PromisePolicyInterface::MAX_HORIZON_DAYS,
      '#required' => TRUE,
    ];
    $date_format = (string) $policy->getDisplaySetting('date_format');
    $form['display']['date_format'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Date format'),
      '#description' => $this->t('A <a href=":url">PHP date format</a> for ship and delivery dates; translate it for each language with Configuration Translation. Now: %example.', [
        ':url' => 'https://www.php.net/manual/datetime.format.php',
        '%example' => $this->dateFormatter->format($now, 'custom', $date_format),
      ]),
      '#default_value' => $date_format,
      '#size' => 20,
      '#maxlength' => 64,
      '#required' => TRUE,
    ];
    $time_format = (string) $policy->getDisplaySetting('time_format');
    $form['display']['time_format'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Cutoff time format'),
      '#description' => $this->t('A PHP date format for the cutoff time, shown where the countdown cannot run. Now: %example.', [
        '%example' => $this->dateFormatter->format($now, 'custom', $time_format),
      ]),
      '#default_value' => $time_format,
      '#size' => 20,
      '#maxlength' => 64,
      '#required' => TRUE,
    ];
    $stored_format = (string) $policy->getDisplaySetting('stored_date_format');
    $form['display']['stored_date_format'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Date format for placed orders'),
      '#description' => $this->t('A PHP date format for the dates promised on orders, in receipts, emails and order pages, which are read long after they are made, so it should include the year. Translate it for each language with Configuration Translation. Now: %example.', [
        '%example' => $this->dateFormatter->format($now, 'custom', $stored_format),
      ]),
      '#default_value' => $stored_format,
      '#size' => 20,
      '#maxlength' => 64,
      '#required' => TRUE,
    ];
    $form['display']['rate_estimates'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show the delivery estimate under each shipping option in checkout'),
      '#default_value' => (bool) $policy->getDisplaySetting('rate_estimates'),
      '#access' => $this->entityTypeManager->hasDefinition('commerce_shipping_method'),
    ];
  }

  /**
   * Adds the preview.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   */
  protected function buildPreview(array &$form, FormStateInterface $form_state, PromisePolicyInterface $policy): void {
    $timezone = ($store = $this->previewStore($form_state)) !== NULL ? $this->calculator->storeTimezone($store)->getName() : (string) ($this->config('system.date')->get('timezone.default') ?: 'UTC');
    $now = $this->time->getCurrentTime();
    $form['preview'] = [
      '#type' => 'details',
      '#title' => $this->t('Preview'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#attributes' => ['id' => self::PREVIEW_ID],
    ];
    $form['preview']['help'] = [
      '#markup' => '<p>' . $this->t('What a customer ordering at this time would be promised, with the settings above, before you save them.') . '</p>',
    ];
    $stores = $this->storeOptions(50);
    $form['preview']['store'] = [
      '#type' => 'select',
      '#title' => $this->t('Store'),
      '#options' => $stores,
      '#access' => count($stores) > 1,
    ];
    $form['preview']['date'] = [
      '#type' => 'date',
      '#title' => $this->t('Order date'),
      '#default_value' => $this->dateFormatter->format($now, 'custom', 'Y-m-d', $timezone),
    ];
    $form['preview']['time'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Order time'),
      '#description' => $this->t("24-hour clock, in the store's time zone (@zone).", ['@zone' => $timezone]),
      '#default_value' => $this->dateFormatter->format($now, 'custom', 'H:i', $timezone),
      '#size' => 6,
      '#maxlength' => 5,
      '#attributes' => ['inputmode' => 'numeric', 'autocomplete' => 'off'],
    ];
    $form['preview']['variation'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Product variation'),
      '#description' => $this->t('Optional: uses its lead times and, with Commerce Stock, its stock.'),
      '#target_type' => 'commerce_product_variation',
      '#maxlength' => 1024,
    ];
    $methods = $this->shippingMethods();
    if ($methods !== NULL && $methods !== []) {
      $form['preview']['shipping_method'] = [
        '#type' => 'select',
        '#title' => $this->t('Shipping method'),
        '#options' => $methods,
        '#empty_option' => $this->t('- Default transit time -'),
        '#empty_value' => '',
      ];
    }
    $form['preview']['result'] = $this->previewResult($form_state, $policy);
    $form['preview']['refresh'] = [
      '#type' => 'submit',
      '#value' => $this->t('Update preview'),
      '#name' => 'preview',
      '#submit' => ['::rebuildPreview'],
      '#limit_validation_errors' => [],
      // Buttons keep Drupal's default AJAX event: mousedown, and Enter or
      // Space from the keyboard.
      '#ajax' => [
        'callback' => '::refreshPreview',
        'wrapper' => self::PREVIEW_ID,
        'disable-refocus' => TRUE,
        'progress' => ['type' => 'throbber', 'message' => $this->t('Updating the preview')],
      ],
    ];
  }

  /**
   * Rebuilds the form so the preview reflects what has been entered.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function rebuildPreview(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild();
  }

  /**
   * Replaces the preview and announces it.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function refreshPreview(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    $response->addCommand(new ReplaceCommand('#' . self::PREVIEW_ID, $form['preview']));
    $response->addCommand(new AnnounceCommand((string) ($form['preview']['result']['#announcement'] ?? $this->t('Preview updated.')), 'polite'));
    return $response;
  }

  /**
   * Builds the preview's result.
   *
   * During the preview request the form is built before its values are
   * processed, so this reads the raw input, turns it into an unsaved
   * policy and validates that before calculating anything.
   *
   * @return array<string, mixed>
   *   A render array with an '#announcement' for screen readers.
   */
  protected function previewResult(FormStateInterface $form_state, PromisePolicyInterface $policy): array {
    $input = $form_state->getUserInput();
    // A copy: the preview must never change the entity the form saves.
    $policy = clone $policy;
    if ($input !== []) {
      $this->policyFromValues($policy, $this->valuesFromInput($input));
    }
    if ((string) $policy->id() === '') {
      // Configuration is validated against the schema of its name, which a
      // new policy without a machine name yet does not have.
      $policy->set('id', 'preview');
    }
    $store = $this->previewStore($form_state);
    if ($store === NULL) {
      return [
        '#markup' => '<p>' . $this->t('Add a store to preview promises.') . '</p>',
        '#announcement' => $this->t('Preview unavailable: there is no store.'),
      ];
    }
    $problems = [];
    foreach ($policy->getTypedData()->validate() as $violation) {
      // The name and machine name do not change a promise.
      if (!in_array($violation->getPropertyPath(), ['id', 'label'], TRUE)) {
        $problems[] = $violation->getMessage();
      }
    }
    if ($policy->getCalendarId() === '' || $problems !== []) {
      return [
        'message' => ['#markup' => '<p>' . $this->t('The preview appears when the settings above are complete and valid.') . '</p>'],
        // Until a calendar is chosen, every other setting is incomplete too;
        // listing them would only be noise.
        'problems' => [
          '#theme' => 'item_list',
          '#items' => $problems,
          '#access' => $policy->getCalendarId() !== '',
        ],
        '#announcement' => $this->t('Preview unavailable until the settings are complete.'),
      ];
    }

    $preview = $input['preview'] ?? [];
    $timezone = $this->calculator->storeTimezone($store);
    $at = $this->previewInstant(is_array($preview) ? $preview : [], $timezone);
    if ($at === NULL) {
      return [
        '#markup' => '<p>' . $this->t('Enter an order date and a 24-hour time such as 13:30.') . '</p>',
        '#announcement' => $this->t('Preview unavailable: the order date or time is not valid.'),
      ];
    }
    $variation = NULL;
    if (is_array($preview) && is_string($preview['variation'] ?? NULL) && $preview['variation'] !== '') {
      $id = EntityAutocomplete::extractEntityIdFromAutocompleteInput($preview['variation']);
      $variation = $id !== NULL ? $this->entityTypeManager->getStorage('commerce_product_variation')->load($id) : NULL;
    }
    $method = NULL;
    if (is_array($preview) && is_string($preview['shipping_method'] ?? NULL) && $preview['shipping_method'] !== '') {
      $found = $this->entityTypeManager->getStorage('commerce_shipping_method')->loadByProperties(['uuid' => $preview['shipping_method']]);
      $method = $found !== [] ? reset($found) : NULL;
    }

    $result = $this->calculator->simulate($policy, $store, $at, $variation instanceof PurchasableEntityInterface ? $variation : NULL, '1', $method ?: NULL);
    $timeline = $result->getTimeline();
    if ($timeline === NULL) {
      $reason = match ($result->getReason()) {
        'backorder_unknown' => $this->t('This item is backordered and has no backorder lead time, so it gets no promise.'),
        'excluded' => $this->t('This policy does not promise products of this type.'),
        'subscriber_error' => $this->t('A custom event subscriber failed; see the recent log messages.'),
        'calendar_error' => $this->t('The business calendar cannot be used; see the recent log messages.'),
        'invalid_settings' => $this->t("This item's lead time is out of range; see the recent log messages."),
        default => $this->t('No promise can be made (@reason).', ['@reason' => (string) $result->getReason()]),
      };
      return [
        '#markup' => '<p>' . $reason . '</p>',
        '#announcement' => $reason,
      ];
    }

    $date_format = (string) $policy->getDisplaySetting('date_format');
    $time_format = (string) $policy->getDisplaySetting('time_format');
    $rows = [];
    foreach (array_slice($timeline->getSegments(), 0, self::PREVIEW_ROWS) as $segment) {
      $rows[] = [
        $this->renderer->formatDate(CalendarDate::fromDateTime($segment->deadline, $timezone), $date_format) . ' ' . $this->dateFormatter->format($segment->deadline->getTimestamp(), 'custom', $time_format, $timezone->getName()),
        $this->renderer->formatDate($segment->shipDate, $date_format),
        $this->arrival($segment, $date_format),
      ];
    }
    $first = $timeline->current();
    return [
      'summary' => [
        '#markup' => '<p>' . $this->renderer->shipText($first, $timezone, $date_format, $time_format) . ($this->renderer->arrivalText($first, $date_format) !== NULL ? ' ' . $this->renderer->arrivalText($first, $date_format) : '') . '</p>',
      ],
      'table' => [
        '#type' => 'table',
        '#caption' => $this->t('The next deadlines and what an order placed before each gets'),
        '#header' => [$this->t('Ordered before'), $this->t('Ships'), $this->t('Arrives')],
        '#rows' => $rows,
        '#attributes' => ['class' => ['delivery-promise-preview__table']],
        '#prefix' => $this->scrollRegionStart($this->t('Preview')),
        '#suffix' => '</div>',
      ],
      'inputs' => $this->inputsNote($result->inputs),
      '#announcement' => $this->t('Preview updated: @summary', ['@summary' => $this->renderer->shipText($first, $timezone, $date_format, $time_format)]),
    ];
  }

  /**
   * Opens a region that scrolls a wide table sideways on a narrow screen.
   *
   * The region is focusable and named so that keyboard users can scroll it.
   */
  public static function scrollRegionStart(string|\Stringable $label): string {
    return '<div class="delivery-promise-scroll" role="region" tabindex="0" aria-label="' . htmlspecialchars((string) $label, ENT_QUOTES, 'UTF-8') . '">';
  }

  /**
   * Describes the days that went into a preview.
   *
   * @return array<string, mixed>
   *   A render array; empty without inputs.
   */
  protected function inputsNote(?PromiseInputs $inputs): array {
    if ($inputs === NULL) {
      return [];
    }
    $transit = $inputs->hasTransit()
      ? $this->t('@min to @max', ['@min' => (int) $inputs->getTransitMin(), '@max' => (int) $inputs->getTransitMax()])
      : $this->t('unknown');
    return [
      '#markup' => '<p class="delivery-promise-preview__note">' . $this->t('Handling @handling, lead time @lead, backorder @backorder, transit @transit business days.', [
        '@handling' => $inputs->getHandlingDays(),
        '@lead' => $inputs->getLeadDays(),
        '@backorder' => $inputs->isBackordered() ? (string) $inputs->getBackorderDays() : $this->t('not backordered'),
        '@transit' => $transit,
      ]) . '</p>',
    ];
  }

  /**
   * Returns a segment's delivery window as text.
   */
  protected function arrival(PromiseSegment $segment, string $date_format): string {
    if ($segment->deliveryEarliest === NULL || $segment->deliveryLatest === NULL) {
      return (string) $this->t('Not promised');
    }
    if ($segment->deliveryEarliest->equals($segment->deliveryLatest)) {
      return $this->renderer->formatDate($segment->deliveryEarliest, $date_format);
    }
    return (string) $this->t('@earliest – @latest', [
      '@earliest' => $this->renderer->formatDate($segment->deliveryEarliest, $date_format),
      '@latest' => $this->renderer->formatDate($segment->deliveryLatest, $date_format),
    ]);
  }

  /**
   * Reads the preview's order instant.
   *
   * @param array<string, mixed> $preview
   *   The preview's raw input.
   * @param \DateTimeZone $timezone
   *   The store's time zone.
   */
  protected function previewInstant(array $preview, \DateTimeZone $timezone): ?\DateTimeImmutable {
    if (!isset($preview['date'])) {
      return new \DateTimeImmutable('@' . $this->time->getCurrentTime());
    }
    try {
      $date = CalendarDate::fromString((string) $preview['date']);
      $minutes = PromiseInputs::parseTime(trim((string) ($preview['time'] ?? '')));
    }
    catch (\InvalidArgumentException) {
      return NULL;
    }
    return $date->atMinutes($timezone, $minutes);
  }

  /**
   * Returns the store the preview is for.
   */
  protected function previewStore(FormStateInterface $form_state): ?StoreInterface {
    $storage = $this->entityTypeManager->getStorage('commerce_store');
    $input = $form_state->getUserInput();
    $id = $input['preview']['store'] ?? NULL;
    if ((is_int($id) || is_string($id)) && $id !== '' && ($store = $storage->load($id)) instanceof StoreInterface) {
      return $store;
    }
    $options = $this->storeOptions(1);
    $first = array_key_first($options);
    $store = $first !== NULL ? $storage->load($first) : NULL;
    return $store instanceof StoreInterface ? $store : NULL;
  }

  /**
   * Returns stores to choose from, the default store first.
   *
   * @param int $limit
   *   The most stores to return.
   *
   * @return array<int|string, string>
   *   Store names keyed by ID.
   */
  protected function storeOptions(int $limit): array {
    $storage = $this->entityTypeManager->getStorage('commerce_store');
    // Store names are public; an administrator of promises may choose among
    // them without the permission to view stores in the admin listing.
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('is_default', 'DESC')->sort('name')->range(0, $limit)->execute();
    $options = [];
    foreach ($storage->loadMultiple($ids) as $id => $store) {
      $options[$id] = (string) $store->label();
    }
    return $options;
  }

  /**
   * Returns the business calendars to choose from.
   *
   * @return array<string, string>
   *   Labels keyed by machine name.
   */
  protected function calendarOptions(): array {
    $options = [];
    foreach ($this->entityTypeManager->getStorage('business_calendar')->loadMultiple() as $id => $calendar) {
      $options[(string) $id] = (string) $calendar->label();
    }
    asort($options, SORT_NATURAL | SORT_FLAG_CASE);
    return $options;
  }

  /**
   * Returns the shipping methods, or NULL without Commerce Shipping.
   *
   * @return array<string, string>|null
   *   Labels keyed by UUID, with the store when there are several stores.
   */
  protected function shippingMethods(): ?array {
    if (!$this->entityTypeManager->hasDefinition('commerce_shipping_method')) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('commerce_shipping_method');
    // Shipping method names are shown to every customer at checkout; giving
    // each one a transit time must not need the shipping administration
    // permission.
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('name')->range(0, self::MAX_SHIPPING_METHODS)->execute();
    $methods = [];
    foreach ($storage->loadMultiple($ids) as $method) {
      $methods[(string) $method->uuid()] = (string) $method->label();
    }
    return $methods;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $cutoff = trim((string) $form_state->getValue('cutoff'));
    try {
      PromiseInputs::parseTime($cutoff);
    }
    catch (\InvalidArgumentException) {
      $form_state->setErrorByName('cutoff', $this->t('Enter the cutoff as a 24-hour time between 00:00 and 24:00, such as 14:00.'));
    }
    $this->validateRange($form_state, ['transit'], $this->t('Transit time'));
    foreach (array_keys((array) $form_state->getValue('shipping_methods', [])) as $uuid) {
      $this->validateRange($form_state, ['shipping_methods', (string) $uuid], NULL);
    }
    if ($form_state->getValue('store_mode') === 'selected' && $this->selectedStoreIds((array) $form_state->getValue('stores', [])) === []) {
      $form_state->setErrorByName('stores', $this->t('Select at least one store, or apply the policy to every store.'));
    }
  }

  /**
   * Returns the store IDs chosen with checkboxes or the autocomplete.
   *
   * @param array<mixed> $value
   *   Checkbox values keyed by ID, or autocomplete items with target_id.
   *
   * @return list<int|string>
   *   The IDs.
   */
  protected function selectedStoreIds(array $value): array {
    $ids = [];
    foreach ($value as $item) {
      $id = is_array($item) ? ($item['target_id'] ?? NULL) : $item;
      if ((is_int($id) || is_string($id)) && $id !== '' && $id !== 0 && $id !== '0') {
        $ids[] = $id;
      }
    }
    return $ids;
  }

  /**
   * Checks a pair of fewest and most transit days.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param list<string> $parents
   *   Where the pair is.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $label
   *   What to call it.
   */
  protected function validateRange(FormStateInterface $form_state, array $parents, $label): void {
    $min = $form_state->getValue([...$parents, 'min']);
    $max = $form_state->getValue([...$parents, 'max']);
    $name = implode('][', $parents);
    if (($min === '' || $min === NULL) !== ($max === '' || $max === NULL)) {
      $form_state->setErrorByName($name . '][' . (($min === '' || $min === NULL) ? 'min' : 'max'), $this->t('Give both the fewest and the most days in transit, or neither.'));
    }
    elseif ($min !== '' && $min !== NULL && (int) $min > (int) $max) {
      $form_state->setErrorByName($name . '][min', $this->t('The fewest days in transit cannot be more than the most.'));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The policy.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function copyFormValuesToEntity(EntityInterface $entity, array $form, FormStateInterface $form_state): void {
    assert($entity instanceof PromisePolicyInterface);
    $values = $form_state->getValues();
    $config = $this->normalize($values);
    $store_ids = $values['store_mode'] === 'selected' ? $this->selectedStoreIds((array) ($values['stores'] ?? [])) : [];
    $config['stores'] = array_values($this->uuidMapper->mapFromIds('commerce_store', $store_ids));
    $this->policyFromValues($entity, $config);
    if ($entity->isNew()) {
      $entity->set('id', $values['id']);
    }
    $entity->set('label', $values['label']);
    $entity->setStatus((bool) $values['status']);
  }

  /**
   * Turns raw input into policy values, as normalize() does for values.
   *
   * @param array<string, mixed> $input
   *   The raw input.
   *
   * @return array<string, mixed>
   *   The values; stores are left out, the preview does not need them.
   */
  protected function valuesFromInput(array $input): array {
    return $this->normalize($input);
  }

  /**
   * Turns submitted or raw values into policy configuration values.
   *
   * @param array<string, mixed> $values
   *   The values.
   *
   * @return array<string, mixed>
   *   Configuration values, without stores.
   */
  protected function normalize(array $values): array {
    $int = static fn (mixed $value): ?int => is_numeric($value) ? (int) $value : NULL;
    $string = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : NULL;
    $transit = (array) ($values['transit'] ?? []);
    $rows = [];
    foreach ((array) ($values['shipping_methods'] ?? []) as $uuid => $row) {
      $row = (array) $row;
      if ($int($row['min'] ?? NULL) === NULL && $int($row['max'] ?? NULL) === NULL) {
        continue;
      }
      $rows[] = [
        'shipping_method' => (string) $uuid,
        'calendar' => $string($row['calendar'] ?? NULL),
        'min' => (int) $int($row['min'] ?? NULL),
        'max' => (int) $int($row['max'] ?? NULL),
      ];
    }
    $display = (array) ($values['display'] ?? []);
    return [
      'variation_types' => array_values(array_filter(array_map('strval', (array) ($values['variation_types'] ?? [])), static fn (string $type): bool => $type !== '' && $type !== '0')),
      'calendar' => (string) $string($values['calendar'] ?? NULL),
      'cutoff' => (string) ($string($values['cutoff'] ?? NULL) ?? ''),
      'clamp_to_closing' => !empty($values['clamp_to_closing']),
      'handling_days' => (int) $int($values['handling_days'] ?? 0),
      'backorder_days' => $int($values['backorder_days'] ?? NULL),
      'transit' => [
        'calendar' => $string($transit['calendar'] ?? NULL),
        'min' => $int($transit['min'] ?? NULL),
        'max' => $int($transit['max'] ?? NULL),
      ],
      'shipping_methods' => $rows,
      'display' => [
        'countdown_hours' => (int) ($int($display['countdown_hours'] ?? NULL) ?? PromisePolicy::DEFAULT_DISPLAY['countdown_hours']),
        'horizon_days' => (int) ($int($display['horizon_days'] ?? NULL) ?? PromisePolicy::DEFAULT_DISPLAY['horizon_days']),
        'date_format' => (string) ($string($display['date_format'] ?? NULL) ?? ''),
        'time_format' => (string) ($string($display['time_format'] ?? NULL) ?? ''),
        'stored_date_format' => (string) ($string($display['stored_date_format'] ?? NULL) ?? ''),
        'rate_estimates' => !empty($display['rate_estimates']),
      ],
    ];
  }

  /**
   * Applies configuration values to a policy.
   *
   * @param \Drupal\commerce_delivery_promise\Entity\PromisePolicyInterface $policy
   *   The policy.
   * @param array<string, mixed> $values
   *   Configuration values.
   */
  protected function policyFromValues(PromisePolicyInterface $policy, array $values): PromisePolicyInterface {
    foreach ($values as $key => $value) {
      $policy->set($key, $value);
    }
    return $policy;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $status = parent::save($form, $form_state);
    $policy = $this->getPolicy();
    $args = ['%label' => (string) $policy->label()];
    $this->messenger()->addStatus($status === SAVED_NEW
      ? $this->t('Created the %label delivery promise policy.', $args)
      : $this->t('Saved the %label delivery promise policy.', $args));
    $form_state->setRedirectUrl($policy->toUrl('collection'));
    return $status;
  }

  /**
   * Returns the policy being edited.
   */
  protected function getPolicy(): PromisePolicyInterface {
    assert($this->entity instanceof PromisePolicyInterface);
    return $this->entity;
  }

}
