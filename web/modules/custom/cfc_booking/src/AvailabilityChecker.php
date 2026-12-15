<?php

namespace Drupal\cfc_booking;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Checks whether a Space is free for a given date/time/duration.
 *
 * field_concurrent_capacity is how many bookings a Space can hold at the
 * same moment: Desk = 19 (19 physical desks), Meeting Room / Studio = 1.
 * A slot is free while fewer than that many non-cancelled bookings overlap
 * it at every moment of the requested range. 0 = no limit at all.
 */
class AvailabilityChecker {

  public const DURATION_HOURS = [
    '1 hour' => 1,
    '2 hours' => 2,
    'Half day (4h)' => 4,
    'Full day (8h)' => 8,
  ];

  // Full business-hours grid, 09:00 through 18:00 (closing). 17:00 and 18:00
  // can never start a valid booking (the shortest duration is 2 hours and
  // closing is 18:00), so they always come back disabled from the standard
  // closing-time check in isFree()/buildMatrix() — same logic path as every
  // other slot, rather than a separate hardcoded placeholder, so the picker
  // shows one consistent available/disabled state across the whole day.
  // Shared by BookingForm (calendar) and findNextAvailable() (homepage "next
  // slot" blocks) — one source of truth.
  public const TIME_SLOTS = ['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00'];

  // Kept for backward compatibility with callers still wiring this through
  // (BookingForm, the booking-datetime-picker component) — now empty since
  // 17:00/18:00 are real slots in TIME_SLOTS above.
  public const PHANTOM_TIME_SLOTS = [];

  /**
   * The establishment closes at 18:00 — no booking may extend past this,
   * regardless of space capacity (applies to Desk too).
   */
  protected const CLOSING_MINUTES = 18 * 60;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns TRUE if the space is free for the requested date/time/duration.
   */
  public function isFree(NodeInterface $space, string $date, string $timeSlot, string $duration, ?int $excludeBookingId = NULL): bool {
    if (!$this->isDurationAllowedForSlot($timeSlot, $duration)) {
      return FALSE;
    }

    [$newStart, $newEnd] = $this->toRange($timeSlot, $duration);
    if ($newEnd > self::CLOSING_MINUTES) {
      return FALSE;
    }

    if ($this->isPastToday($date, $newStart)) {
      return FALSE;
    }

    foreach ($this->closedRanges($space, $date) as [$existingStart, $existingEnd]) {
      if ($newStart < $existingEnd && $existingStart < $newEnd) {
        return FALSE;
      }
    }

    $capacity = $this->capacity($space);
    if ($capacity === 0) {
      return TRUE;
    }

    return $this->hasRoom($this->bookedRanges($space, $date, $excludeBookingId), $newStart, $newEnd, $capacity);
  }

  /**
   * Builds a full availability matrix for a space across the given dates,
   * time slots and durations — used to populate a date/time picker without
   * a query per cell (one query per date instead).
   *
   * $excludeBookingId lets a booking being modified (BookingForm's edit
   * mode) see its own current slot as available rather than blocked by
   * itself — same reasoning as isFree()'s own $excludeBookingId.
   *
   * @return array
   *   [date => [timeSlot => [duration => bool free]]]
   */
  public function buildMatrix(NodeInterface $space, array $dates, array $timeSlots, array $durations, ?int $excludeBookingId = NULL): array {
    $capacity = $this->capacity($space);

    $matrix = [];
    foreach ($dates as $date) {
      $closed = $this->closedRanges($space, $date);
      $booked = $capacity === 0 ? [] : $this->bookedRanges($space, $date, $excludeBookingId);
      $matrix[$date] = [];
      foreach ($timeSlots as $slot) {
        $matrix[$date][$slot] = [];
        foreach ($durations as $duration) {
          if (!$this->isDurationAllowedForSlot($slot, $duration)) {
            $matrix[$date][$slot][$duration] = FALSE;
            continue;
          }
          [$start, $end] = $this->toRange($slot, $duration);
          if ($end > self::CLOSING_MINUTES || $this->isPastToday($date, $start)) {
            $matrix[$date][$slot][$duration] = FALSE;
            continue;
          }
          $matrix[$date][$slot][$duration] = !$this->overlapsAny($closed, $start, $end)
            && ($capacity === 0 || $this->hasRoom($booked, $start, $end, $capacity));
        }
      }
    }
    return $matrix;
  }

  /**
   * Finds the first free [date, time] slot for a space/duration, starting
   * today — used by the homepage "next available slot" blocks. Stops at the
   * first hit instead of building a full matrix (buildMatrix()'s job when
   * the caller needs the whole grid, e.g. the booking calendar).
   *
   * @return array{date: string, time: string}|null
   */
  public function findNextAvailable(NodeInterface $space, string $duration, int $daysAhead = 14): ?array {
    $capacity = $this->capacity($space);
    $now = new \DateTime('now');
    $today = (clone $now)->setTime(0, 0);

    for ($i = 0; $i < $daysAhead; $i++) {
      $date = (clone $today)->modify("+$i days");
      $iso = $date->format('Y-m-d');
      $closed = $this->closedRanges($space, $iso);
      $booked = $capacity === 0 ? [] : $this->bookedRanges($space, $iso);

      foreach (self::TIME_SLOTS as $slot) {
        if (!$this->isDurationAllowedForSlot($slot, $duration)) {
          continue;
        }
        [$start, $end] = $this->toRange($slot, $duration);
        if ($end > self::CLOSING_MINUTES || $this->isPastToday($iso, $start)) {
          continue;
        }
        if (!$this->overlapsAny($closed, $start, $end)
          && ($capacity === 0 || $this->hasRoom($booked, $start, $end, $capacity))) {
          return ['date' => $iso, 'time' => $slot];
        }
      }
    }
    return NULL;
  }

  /**
   * Hour-by-hour occupancy of a space on one date, 09:00 to 17:00 (each row
   * covers [hour, hour+1)). Used by the Desk occupancy admin page and by the
   * booking calendar's "X desks left" / "Full" labels.
   *
   * Bookings always start and end on the hour, so the number running at the
   * start of an hour is the number running for the whole hour.
   *
   * @return array<string, array{booked: int, free: int|null, closed: bool}>
   *   Keyed by "HH:00". free is NULL for a space with no limit (capacity 0).
   */
  public function hourlyOccupancy(NodeInterface $space, string $date, ?int $excludeBookingId = NULL): array {
    $capacity = $this->capacity($space);
    $closed = $this->closedRanges($space, $date);
    $booked = $this->bookedRanges($space, $date, $excludeBookingId);

    $hours = [];
    for ($start = 9 * 60; $start < self::CLOSING_MINUTES; $start += 60) {
      $running = 0;
      foreach ($booked as [$bookedStart, $bookedEnd]) {
        if ($bookedStart <= $start && $start < $bookedEnd) {
          $running++;
        }
      }
      $hours[sprintf('%02d:00', intdiv($start, 60))] = [
        'booked' => $running,
        'free' => $capacity === 0 ? NULL : max(0, $capacity - $running),
        'closed' => $this->overlapsAny($closed, $start, $start + 60),
      ];
    }
    return $hours;
  }

  /**
   * TRUE if the request is refused only because every unit of a
   * multi-unit space (Desk) is already taken — lets callers say "all desks
   * are booked" instead of a generic "not available".
   */
  public function isFull(NodeInterface $space, string $date, string $timeSlot, string $duration, ?int $excludeBookingId = NULL): bool {
    $capacity = $this->capacity($space);
    if ($capacity <= 1) {
      return FALSE;
    }
    [$start, $end] = $this->toRange($timeSlot, $duration);
    return !$this->hasRoom($this->bookedRanges($space, $date, $excludeBookingId), $start, $end, $capacity);
  }

  /**
   * How many bookings the space holds at the same moment (0 = no limit).
   */
  public function capacity(NodeInterface $space): int {
    return max(0, (int) $space->get('field_concurrent_capacity')->value);
  }

  /**
   * TRUE if any of $ranges overlaps [$start, $end).
   */
  protected function overlapsAny(array $ranges, int $start, int $end): bool {
    foreach ($ranges as [$rangeStart, $rangeEnd]) {
      if ($start < $rangeEnd && $rangeStart < $end) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * TRUE if fewer than $capacity bookings are running at every moment of
   * [$start, $end).
   *
   * Counts bookings moment by moment rather than simply counting every
   * booking that overlaps the range: 10 bookings 09:00-11:00 plus 10
   * bookings 11:00-13:00 overlap a 09:00-13:00 request 20 times, yet never
   * more than 10 desks are taken at once. The busiest moment is always
   * either the start of the range or the start of a booking inside it, so
   * only those points need checking. With $capacity = 1 this is exactly the
   * old "any overlap blocks" rule.
   */
  protected function hasRoom(array $booked, int $start, int $end, int $capacity): bool {
    $points = [$start];
    foreach ($booked as [$bookedStart]) {
      if ($bookedStart > $start && $bookedStart < $end) {
        $points[] = $bookedStart;
      }
    }
    foreach ($points as $point) {
      $running = 0;
      foreach ($booked as [$bookedStart, $bookedEnd]) {
        if ($bookedStart <= $point && $point < $bookedEnd) {
          $running++;
        }
      }
      if ($running >= $capacity) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Returns the [startMinutes, endMinutes] ranges of existing non-cancelled
   * bookings for a space on a given date (one query).
   */
  protected function bookedRanges(NodeInterface $space, string $date, ?int $excludeBookingId = NULL): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', 'booking')
      ->condition('field_space', $space->id())
      ->condition('field_booking_date', $date)
      ->condition('field_status', 'cancelled', '<>')
      ->accessCheck(FALSE);
    if ($excludeBookingId) {
      $query->condition('nid', $excludeBookingId, '<>');
    }
    $existing_ids = $query->execute();

    $ranges = [];
    foreach ($storage->loadMultiple($existing_ids) as $existing) {
      $ranges[] = $this->toRange(
        $existing->get('field_time_slot')->value,
        $existing->get('field_duration')->value
      );
    }
    return $ranges;
  }

  /**
   * Returns the [startMinutes, endMinutes] ranges blocked by published
   * "Closure" nodes for a space on a given date — a Closure with no Space
   * set applies to every space, and one with "full day" checked blocks the
   * entire 00:00-24:00 range regardless of this Space's own capacity model
   * (so it blocks Desk too, which otherwise never consults booked ranges).
   */
  protected function closedRanges(NodeInterface $space, string $date): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->condition('type', 'closure')
      ->condition('status', 1)
      ->condition('field_closure_date', $date)
      ->accessCheck(FALSE)
      ->execute();

    $ranges = [];
    foreach ($storage->loadMultiple($ids) as $closure) {
      $space_ref = $closure->get('field_closure_space');
      if (!$space_ref->isEmpty() && (int) $space_ref->target_id !== (int) $space->id()) {
        continue;
      }
      if ((bool) $closure->get('field_full_day')->value) {
        $ranges[] = [0, 24 * 60];
        continue;
      }
      $timeSlot = (string) $closure->get('field_closure_time_slot')->value;
      $duration = (string) $closure->get('field_closure_duration')->value;
      if ($timeSlot === '' || $duration === '') {
        continue;
      }
      $ranges[] = $this->toRange($timeSlot, $duration);
    }
    return $ranges;
  }

  /**
   * TRUE if $date is today and $startMinutes has already passed — a slot
   * that's technically unbooked but already started can't be reserved.
   * Shared by isFree(), buildMatrix() and findNextAvailable() so the
   * calendar grid, the submit-time check and the "next available slot"
   * widget always agree on what counts as bookable today.
   */
  protected function isPastToday(string $date, int $startMinutes): bool {
    $now = new \DateTime('now');
    if ($date !== $now->format('Y-m-d')) {
      return FALSE;
    }
    return $startMinutes <= ((int) $now->format('H') * 60 + (int) $now->format('i'));
  }

  /**
   * A "Full day (8h)" booking must start at opening (09:00) — closing time
   * alone would also let it start at 10:00 (10:00 + 8h = 18:00 exactly), but
   * a "full day" is meant to span the whole business day, not just any 8h
   * window that happens to fit. Every other duration is only bound by the
   * closing-time check in the caller.
   */
  protected function isDurationAllowedForSlot(string $timeSlot, string $duration): bool {
    if ($duration === 'Full day (8h)') {
      return $timeSlot === '09:00';
    }
    return TRUE;
  }

  /**
   * Converts a "HH:MM" + duration label into a [startMinutes, endMinutes] range.
   */
  protected function toRange(string $timeSlot, string $duration): array {
    [$hours, $minutes] = array_map('intval', explode(':', $timeSlot) + [0, 0]);
    $start = $hours * 60 + $minutes;
    // A full day holds its place until closing (18:00), as it is shown
    // everywhere, not just 8h after it starts.
    $end = $duration === 'Full day (8h)' ? self::CLOSING_MINUTES : $start + (self::DURATION_HOURS[$duration] ?? 1) * 60;
    return [$start, $end];
  }

  /**
   * Formats a "HH:MM" start time + duration label as a "HH:MM - HH:MM"
   * clock-time range — used wherever a booking's time needs to show exactly
   * when it ends, not just a start time + an abstract duration label (e.g.
   * "15:00 - 17:00" instead of just "15:00").
   *
   * "Full day" is always shown ending at closing time (18:00) rather than
   * the literal start+8h arithmetic (which would read e.g. "09:00 - 17:00")
   * — it's meant to read as the whole business day, same rule the public
   * booking-datetime-picker component's own endTime() already applies;
   * this was the one place still doing the literal math instead (confirmed
   * in a live screenshot — the backoffice "locked" summary showed
   * "09:00 - 17:00" for a Full day booking that starts at 09:00).
   */
  public static function formatTimeRange(string $timeSlot, string $duration): string {
    [$hours, $minutes] = array_map('intval', explode(':', $timeSlot) + [0, 0]);
    $start = $hours * 60 + $minutes;
    $end = $duration === 'Full day (8h)' ? self::CLOSING_MINUTES : $start + (self::DURATION_HOURS[$duration] ?? 1) * 60;
    return sprintf('%02d:%02d - %02d:%02d', intdiv($start, 60), $start % 60, intdiv($end, 60), $end % 60);
  }

}
