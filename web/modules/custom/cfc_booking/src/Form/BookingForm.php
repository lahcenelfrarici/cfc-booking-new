<?php

namespace Drupal\cfc_booking\Form;

use Drupal\cfc_booking\AvailabilityChecker;
use Drupal\cfc_booking\BookingCreator;
use Drupal\cfc_content\ContentRepository;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Single-page booking form: space, date, time, duration, guests.
 *
 * No multistep wizard, no separate availability API — the space list is
 * filtered by the user's role server-side, and availability is re-checked
 * in validateForm() under a short-lived lock. See the account/booking MVP
 * plan for the reasoning.
 */
class BookingForm extends FormBase {

  protected const INPUT_CLASSES = ['w-full', 'border', 'border-neutral-200', 'rounded-xl', 'px-4', 'py-3', 'text-[14px]', 'text-neutral-900', 'bg-white', 'focus:outline-none', 'focus:border-[#9F5434]'];

  public function __construct(
    protected ContentRepository $contentRepository,
    protected AvailabilityChecker $availabilityChecker,
    protected BookingCreator $bookingCreator,
    protected AccountProxyInterface $currentUser,
    protected EntityTypeManagerInterface $cfcEntityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('cfc_content.repository'),
      $container->get('cfc_booking.availability_checker'),
      $container->get('cfc_booking.creator'),
      $container->get('current_user'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'cfc_booking_form';
  }

  /**
   * Returns the Space data eligible for the current user's role.
   */
  protected function eligibleSpaces(): array {
    return $this->bookingCreator->eligibleSpaces($this->currentUser->getRoles());
  }


  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?string $initial_space = NULL, ?NodeInterface $edit_booking = NULL): array {
    $form['#attributes']['class'][] = 'space-y-5';
    $spaces = $this->eligibleSpaces();

    // Modify mode (ModifyBookingController): pre-fill everything from the
    // existing booking instead of starting blank. $edit_booking's ownership
    // and "still upcoming" status are already checked by that controller
    // before this form is even built.
    $editing_space_id = NULL;
    $initial_date = $initial_time = $initial_duration = '';
    if ($edit_booking) {
      $form['edit_booking_id'] = ['#type' => 'value', '#value' => (int) $edit_booking->id()];
      $editing_space_nid = (int) $edit_booking->get('field_space')->target_id;
      foreach ($spaces as $id => $space) {
        if ((int) $space['nid'] === $editing_space_nid) {
          $editing_space_id = $id;
          break;
        }
      }
      // Form state's current value wins once the user has clicked anything
      // in the calendar (an AJAX rebuild after picking a new date/time for
      // the same space) — only a genuinely fresh load falls back to the
      // booking's original slot.
      $initial_date = (string) ($form_state->getValue('booking_date') ?: $edit_booking->get('field_booking_date')->value);
      $initial_time = (string) ($form_state->getValue('time_slot') ?: $edit_booking->get('field_time_slot')->value);
      $initial_duration = (string) ($form_state->getValue('duration') ?: $edit_booking->get('field_duration')->value);
    }

    if (!$spaces) {
      $form['empty'] = [
        '#markup' => '<p class="text-neutral-500 text-[14px]">No spaces are currently available for your account type.</p>',
      ];
      return $form;
    }

    // Some spaces are restricted by account type (e.g. Desk/Meeting Room are
    // journalist-only). Rather than silently omitting their cards, tell the
    // user why — otherwise "only Studio shows up" reads as a bug rather than
    // the intended access rule. Today the only combination this triggers for
    // is CFC Member accounts (Studio-only), hence the specific copy below —
    // revisit if a second restricted combination is ever introduced.
    $all_titles = array_column($this->contentRepository->getSpaces(), 'title');
    $eligible_titles = array_column($spaces, 'title');
    $hidden_titles = array_diff($all_titles, $eligible_titles);
    $form['space_section_header'] = [
      '#markup' => Markup::create($this->spaceSectionHeaderMarkup((bool) $hidden_titles)),
    ];

    $space_options = array_combine(array_column($spaces, 'id'), array_column($spaces, 'title'));
    $selected_space_id = $form_state->getValue('space')
      ?: (($initial_space && isset($space_options[$initial_space])) ? $initial_space : NULL)
      ?: $editing_space_id;

    // The date/time/duration hidden fields still hold whatever was POSTed
    // alongside the space card's AJAX request — normally their stale values
    // from before a space was even picked (e.g. duration="1 hour", the
    // fallback default shown before any space is selected). Form API
    // prioritises that submitted input over the freshly computed
    // #default_value on rebuild, so without this the hidden fields silently
    // keep the old value even though the visible picker correctly shows the
    // new space's real default — leading to "duration not available" errors
    // on submit unless the user happens to click a duration button
    // explicitly. Tracking the last-seen space in $form_state (persisted
    // across AJAX rebuilds via the form cache) and clearing those three
    // inputs whenever it changes forces the rebuilt wrapper to use its
    // fresh, space-correct defaults.
    if ($form_state->get('cfc_last_space') !== $selected_space_id) {
      $user_input = &$form_state->getUserInput();
      unset($user_input['booking_date'], $user_input['time_slot'], $user_input['duration']);
      $form_state->set('cfc_last_space', $selected_space_id);
    }

    $form['space'] = [
      '#type' => 'select',
      '#title' => $this->t('Space'),
      '#options' => $space_options,
      '#default_value' => $selected_space_id,
      '#empty_option' => $this->t('— Select a space —'),
      '#required' => TRUE,
      '#attributes' => ['class' => self::INPUT_CLASSES],
      '#ajax' => [
        'callback' => '::updateDatetimeAjax',
        'wrapper' => 'cfc-datetime-wrapper',
        'event' => 'change',
      ],
      // The visible picker is a card grid (#prefix) instead of the raw
      // <select> (hidden via CSS, see components.css) — clicking a card
      // sets the select's value + dispatches change, which both the #ajax
      // above and (if anything else ever depends on it) #states pick up
      // normally, same pattern as account_type/cfc_company elsewhere.
      '#prefix' => Markup::create($this->spaceCardsMarkup($spaces, $selected_space_id)),
      '#suffix' => Markup::create($this->studioDeliveryInfoMarkup()),
    ];

    $form['datetime_wrapper'] = $this->buildDatetimeWrapper($spaces[$selected_space_id] ?? NULL, $initial_date, $initial_time, $initial_duration, $edit_booking?->id());

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $edit_booking ? $this->t('Update reservation') : $this->t('Make a reservation'),
      '#attributes' => ['class' => ['w-full', 'bg-[#9F5434]', 'hover:bg-[#8A4A2E]', 'text-white', 'py-3.5', 'rounded-2xl', 'font-semibold', 'text-[14px]', 'transition-colors']],
    ];

    return $form;
  }

  /**
   * Markup for the space picker: a card per eligible space (title,
   * description, capacity, price), matching the prototype's SpaceSelect.
   * Clicking a card writes into the real (CSS-hidden) 'space' select and
   * dispatches change — same pattern as the "Who are you?" account type
   * cards. Always wrapped in Markup::create() at the call site: Xss::filter()
   * mangles Alpine's `x-data="{ ... }"` syntax otherwise (learned earlier
   * in this project, twice).
   */
  protected function spaceCardsMarkup(array $spaces, ?string $selected): string {
    $cards = '';
    foreach ($spaces as $space) {
      $id = Html::escape($space['id']);
      $title = Html::escape($space['title']);
      $subtitle = Html::escape($space['subtitle']);
      $summary = Html::escape($space['summary']);
      $meta = Html::escape($space['capacity_meta']);
      $price = Html::escape($space['price_label']);

      if (!empty($space['highlight'])) {
        $unselected_classes = 'bg-[#9F5434] border-[#9F5434] text-white';
        $selected_classes = 'bg-[#9F5434] border-white ring-4 ring-[#9F5434] text-white -translate-y-1 shadow-[0_20px_50px_-20px_rgba(159,84,52,0.5)]';
        $eyebrow_class = 'text-white/60';
        $desc_class = 'text-white/80';
        $meta_class = 'text-white/70';
        $price_class = 'text-white/80';
        $badge_class = 'bg-white text-[#9F5434]';
      }
      else {
        $unselected_classes = 'bg-white border-neutral-200 hover:border-neutral-400';
        $selected_classes = 'bg-[#9F5434]/[0.06] border-[#9F5434] -translate-y-1 shadow-[0_20px_50px_-20px_rgba(159,84,52,0.35)]';
        $eyebrow_class = 'text-neutral-400';
        $desc_class = 'text-neutral-500';
        $meta_class = 'text-neutral-400';
        $price_class = 'text-[#9F5434]';
        $badge_class = 'bg-[#9F5434] text-white';
      }

      $cards .= <<<HTML
        <button
          type="button"
          x-on:click="
            selectedSpace = '{$id}';
            jQuery('#edit-space').val('{$id}').trigger('change');
          "
          x-bind:class="selectedSpace === '{$id}' ? '{$selected_classes} border-2' : '{$unselected_classes} border'"
          class="relative text-left rounded-2xl p-7 transition-all duration-150"
        >
          <div
            x-show="selectedSpace === '{$id}'"
            x-cloak
            class="absolute top-4 right-4 w-6 h-6 rounded-full flex items-center justify-center {$badge_class}"
          >
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" class="w-3.5 h-3.5"><path d="M20 6 9 17l-5-5" /></svg>
          </div>
          <div class="text-[11px] uppercase tracking-[0.16em] mb-2 font-semibold {$eyebrow_class}">{$subtitle}</div>
          <h3 class="tracking-tight mb-3" style="font-size: 24px; font-weight: 600; letter-spacing: -0.02em;">{$title}</h3>
          <p class="leading-relaxed mb-6 text-[13px] {$desc_class}">{$summary}</p>
          <div class="text-[12px] mb-1 {$meta_class}">{$meta}</div>
          <div class="text-[13px] font-semibold {$price_class}">{$price}</div>
        </button>
        HTML;
    }

    $selected_js = Html::escape((string) $selected);
    $grid_classes = count($spaces) === 1 ? 'grid-cols-1 max-w-[420px]' : 'grid-cols-1 sm:grid-cols-3';
    return <<<HTML
      <div class="mb-8">
        <div class="grid {$grid_classes} gap-5" x-data="{ selectedSpace: '{$selected_js}' }">
          {$cards}
        </div>
      </div>
      HTML;
  }

  /**
   * Markup for the "Step 2 · Select a space" eyebrow + heading shown above
   * the space picker, plus the "CFC Members have access to the Podcast
   * Studio only" notice nested inside it when $show_restriction_notice is
   * TRUE (today: CFC Member accounts only — eligibleSpaces() hid at least
   * one space for the current account type).
   */
  protected function spaceSectionHeaderMarkup(bool $show_restriction_notice): string {
    $notice = $show_restriction_notice ? <<<'HTML'
      <div class="mt-6 flex items-start gap-3 bg-[#9F5434]/[0.06] border border-[#9F5434]/25 rounded-xl px-5 py-4 max-w-[580px]">
        <span class="icon shrink-0 w-4 h-4 text-[#9F5434] mt-0.5"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10" /><line x1="12" x2="12" y1="8" y2="12" /><line x1="12" x2="12.01" y1="16" y2="16" /></svg></span>
        <p class="text-[13px] text-[#9F5434] leading-relaxed">
          <span style="font-weight: 700;">CFC Members have access to the Podcast Studio only.</span> Meeting Rooms and Desks are not available.
        </p>
      </div>
      HTML
      : '';

    return <<<HTML
      <div class="mb-8">
        <div class="text-[12px] uppercase tracking-[0.18em] text-[#9F5434] mb-3" style="font-weight: 600;">Step 2 · Select a space</div>
        <h1 class="tracking-tight text-[30px] md:text-[48px] font-semibold tracking-[-0.025em]">Which space do you need?</h1>
        {$notice}
      </div>
      HTML;
  }

  /**
   * Markup for the static "Studio delivery information" box shown below the
   * space grid regardless of which space is selected.
   */
  protected function studioDeliveryInfoMarkup(): string {
    return <<<'HTML'
      <div class="mt-8 bg-[#9F5434]/5 border border-[#9F5434]/20 rounded-2xl p-6">
        <div class="flex items-center gap-2 text-[12px] uppercase tracking-[0.16em] text-[#9F5434] mb-4" style="font-weight: 700;">
          <span class="icon shrink-0 w-4 h-4"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z" /><path d="M19 10v2a7 7 0 0 1-14 0v-2" /><line x1="12" x2="12" y1="19" y2="22" /></svg></span>
          Studio delivery information
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-5 sm:gap-6 text-[13px] text-neutral-600">
          <div>
            <div class="text-neutral-900 mb-1" style="font-weight: 600;">Raw footage</div>
            <div>Raw footage is delivered without editing.</div>
          </div>
          <div>
            <div class="text-neutral-900 mb-1" style="font-weight: 600;">Delivery timeline</div>
            <div>Recordings of 1–2 hours: delivered the same day.<br>Half-day recordings: within a maximum of 24 hours.</div>
          </div>
          <div>
            <div class="text-neutral-900 mb-1" style="font-weight: 600;">Delivery method</div>
            <div>Via WeTransfer or directly onto the client's hard drive.</div>
          </div>
        </div>
      </div>
      HTML;
  }

  /**
   * Builds the container holding the hidden date/time/duration fields and
   * the visual calendar/time-slot/duration picker component. Rebuilt
   * whenever the selected space changes (via #ajax on the 'space' select).
   */
  protected function buildDatetimeWrapper(?array $space_data, string $initial_date = '', string $initial_time = '', string $initial_duration = '', ?int $exclude_booking_id = NULL): array {
    $wrapper = [
      '#type' => 'container',
      '#attributes' => ['id' => 'cfc-datetime-wrapper'],
    ];

    $durations = $space_data['slot_durations'] ?? array_keys(AvailabilityChecker::DURATION_HOURS);
    $default_duration = $durations[0] ?? '1 hour';

    $wrapper['booking_date'] = [
      '#type' => 'hidden',
      '#required' => TRUE,
      '#default_value' => $initial_date,
      '#attributes' => ['id' => 'cfc-booking-date'],
    ];
    $wrapper['time_slot'] = [
      '#type' => 'hidden',
      '#required' => TRUE,
      '#default_value' => $initial_time,
      '#attributes' => ['id' => 'cfc-booking-time'],
    ];
    $wrapper['duration'] = [
      '#type' => 'hidden',
      '#required' => TRUE,
      '#default_value' => $initial_duration ?: $default_duration,
      '#attributes' => ['id' => 'cfc-booking-duration'],
    ];

    $days = $this->next14Days($initial_date);
    $matrix = [];
    // Desks left per date and hour, only for a space with several units
    // (Desk): drives the "X left" / "Full" labels in the calendar.
    $remaining = [];
    $capacity = 0;
    if ($space_data) {
      $space_node = $this->cfcEntityTypeManager->getStorage('node')->load($space_data['nid']);
      $matrix = $this->availabilityChecker->buildMatrix($space_node, array_column($days, 'iso'), AvailabilityChecker::TIME_SLOTS, $durations, $exclude_booking_id);
      $capacity = $this->availabilityChecker->capacity($space_node);
      if ($capacity > 1) {
        foreach (array_column($days, 'iso') as $iso) {
          foreach ($this->availabilityChecker->hourlyOccupancy($space_node, $iso, $exclude_booking_id) as $hour => $row) {
            $remaining[$iso][$hour] = $row['closed'] ? NULL : $row['free'];
          }
        }
      }
    }

    $wrapper['picker'] = [
      '#type' => 'component',
      '#component' => 'cfc_media_hub:booking-datetime-picker',
      '#props' => [
        'has_space' => (bool) $space_data,
        'days' => $days,
        'time_slots' => AvailabilityChecker::TIME_SLOTS,
        'durations' => $durations,
        'durations_json' => Json::encode($durations),
        'matrix' => Json::encode($matrix),
        'remaining_json' => Json::encode((object) $remaining),
        'capacity' => $capacity,
        'duration_hours_json' => Json::encode(AvailabilityChecker::DURATION_HOURS),
        'phantom_slots' => AvailabilityChecker::PHANTOM_TIME_SLOTS,
        'default_duration' => $default_duration,
        'date_field_id' => 'cfc-booking-date',
        'time_field_id' => 'cfc-booking-time',
        'duration_field_id' => 'cfc-booking-duration',
        'initial_date' => $initial_date,
        'initial_time' => $initial_time,
        'initial_duration' => $initial_duration ?: $default_duration,
      ],
    ];

    return $wrapper;
  }

  /**
   * Returns 14 days as [iso, weekday, day, month] for the calendar, starting
   * today — unless $anchor_date falls outside that window (editing a
   * booking made further out than 2 weeks from now), in which case the
   * window starts at $anchor_date instead so its own cell is actually
   * visible and selectable. Same reasoning as the admin booking picker's
   * identical re-anchoring logic.
   */
  protected function next14Days(string $anchor_date = ''): array {
    $today = new \DateTime('today');
    $window_start = $today;
    if ($anchor_date) {
      $anchor_dt = \DateTime::createFromFormat('Y-m-d', $anchor_date) ?: NULL;
      $anchor_dt?->setTime(0, 0);
      if ($anchor_dt && ($anchor_dt < $today || $anchor_dt > (clone $today)->modify('+13 days'))) {
        $window_start = $anchor_dt;
      }
    }

    $days = [];
    for ($i = 0; $i < 14; $i++) {
      $date = (clone $window_start)->modify("+$i days");
      $days[] = [
        'iso' => $date->format('Y-m-d'),
        'weekday' => $date->format('D'),
        'day' => $date->format('j'),
        'month' => $date->format('M'),
      ];
    }
    return $days;
  }

  /**
   * #ajax callback for the 'space' select: returns the rebuilt datetime
   * wrapper (calendar/time-grid/duration) for the newly selected space.
   */
  public function updateDatetimeAjax(array &$form, FormStateInterface $form_state): array {
    return $form['datetime_wrapper'];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $spaces = $this->eligibleSpaces();
    $space_id = $form_state->getValue('space');
    $space_data = $spaces[$space_id] ?? NULL;

    if (!$space_data) {
      $form_state->setErrorByName('space', $this->t('Please select a valid space for your account type.'));
      return;
    }

    $duration = $form_state->getValue('duration');
    if (!in_array($duration, $space_data['slot_durations'], TRUE)) {
      $form_state->setErrorByName('duration', $this->t('"@duration" is not available for @space. Available durations: @list', [
        '@duration' => $duration,
        '@space' => $space_data['title'],
        '@list' => implode(', ', $space_data['slot_durations']),
      ]));
      return;
    }

    $date = $form_state->getValue('booking_date');
    $time_slot = $form_state->getValue('time_slot');

    // Re-check availability under a short-lived lock so two near-simultaneous
    // submissions for the same slot can't both pass.
    $lock_name = 'cfc_booking:' . $space_id . ':' . $date;
    $lock = \Drupal::lock();
    if (!$lock->acquire($lock_name, 5)) {
      $form_state->setErrorByName('time_slot', $this->t('This slot is being booked by someone else right now — please try again in a moment.'));
      return;
    }
    $form_state->set('cfc_lock_name', $lock_name);

    $space_node = $this->cfcEntityTypeManager->getStorage('node')->load($space_data['nid']);
    $exclude_booking_id = $form_state->getValue('edit_booking_id');
    $exclude = $exclude_booking_id ? (int) $exclude_booking_id : NULL;
    if (!$this->availabilityChecker->isFree($space_node, $date, $time_slot, $duration, $exclude)) {
      $lock->release($lock_name);
      if ($this->availabilityChecker->isFull($space_node, $date, $time_slot, $duration, $exclude)) {
        $form_state->setErrorByName('time_slot', $this->t('All @count desks are already booked for this time. Please choose another time or another day.', ['@count' => $this->availabilityChecker->capacity($space_node)]));
      }
      else {
        $form_state->setErrorByName('time_slot', $this->t('This slot is no longer available for @space. Please choose another time.', ['@space' => $space_data['title']]));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $spaces = $this->eligibleSpaces();
    $space_id = $form_state->getValue('space');
    $space_data = $spaces[$space_id];
    $duration = $form_state->getValue('duration');
    $date = $form_state->getValue('booking_date');
    $time = $form_state->getValue('time_slot');

    $edit_booking_id = $form_state->getValue('edit_booking_id');
    if ($edit_booking_id) {
      $booking = $this->cfcEntityTypeManager->getStorage('node')->load((int) $edit_booking_id);
      $this->bookingCreator->update($booking, $space_data, $date, $time, $duration);

      if ($lock_name = $form_state->get('cfc_lock_name')) {
        \Drupal::lock()->release($lock_name);
      }

      $this->messenger()->addStatus($this->t('Reservation @ref has been updated.', ['@ref' => (string) $booking->get('field_reference')->value]));
      $form_state->setRedirectUrl(Url::fromRoute('cfc_pages.account'));
      return;
    }

    $booking = $this->bookingCreator->create(
      $space_data,
      (int) $this->currentUser->id(),
      $date,
      $time,
      $duration,
    );

    if ($lock_name = $form_state->get('cfc_lock_name')) {
      \Drupal::lock()->release($lock_name);
    }

    $this->messenger()->addStatus($this->t('Reservation @ref created — please review the details below.', ['@ref' => (string) $booking->get('field_reference')->value]));
    $form_state->setRedirectUrl(Url::fromRoute('cfc_booking.review', ['node' => $booking->id()]));
  }

}
