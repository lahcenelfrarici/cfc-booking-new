<?php

/**
 * @file
 * Demo Desk bookings to show the 19-desk limit (calendar "Full" / "X left"
 * labels and the Desk occupancy admin page).
 *
 * Create:  drush php:script scripts/desk-demo-bookings.php
 * Delete:  drush php:script scripts/desk-demo-bookings.php -- delete
 *
 * Bookings get normal sequential references (RES-YYYY-NNNN) from the site's
 * own generator, belong to user 1 and send no email. They are recognised for
 * deletion by their title, which starts with "DEMO Desk".
 *
 * Plan (Desk, 19 desks):
 * - 22/12/2026: 19 bookings 09:00-13:00 → morning full, afternoon free
 * - 23/12/2026: 19 bookings 09:00-18:00 → whole day full
 * - 24/12/2026: 7 bookings 09:00-11:00  → 12 desks left
 * - 27/12/2026: 1 booking 09:00-18:00 + 1 booking 09:00-11:00
 */

const DEMO_TITLE_PREFIX = 'DEMO Desk';

$storage = \Drupal::entityTypeManager()->getStorage('node');

$existing = $storage->getQuery()
  ->accessCheck(FALSE)
  ->condition('type', 'booking')
  ->condition('title', DEMO_TITLE_PREFIX, 'STARTS_WITH')
  ->execute();

if (in_array('delete', $extra ?? [], TRUE)) {
  $storage->delete($storage->loadMultiple($existing));
  echo 'Deleted ' . count($existing) . " demo Desk bookings.\n";
  return;
}

if ($existing) {
  echo count($existing) . " demo Desk bookings already exist, nothing created. Delete them first with: -- delete\n";
  return;
}

$desks = $storage->loadByProperties(['type' => 'space', 'field_machine_key' => 'desk']);
$desk = reset($desks);
if (!$desk) {
  echo "No Desk space found.\n";
  return;
}

$plan = [
  ['2026-12-22', '09:00', 'Half day (4h)', 19],
  ['2026-12-23', '09:00', 'Full day (8h)', 19],
  ['2026-12-24', '09:00', '2 hours', 7],
  ['2026-12-27', '09:00', 'Full day (8h)', 1],
  ['2026-12-27', '09:00', '2 hours', 1],
];

$generator = \Drupal::service('cfc_booking.reference_generator');
$created = [];
foreach ($plan as [$date, $time, $duration, $count]) {
  for ($i = 0; $i < $count; $i++) {
    $reference = $generator->next();
    $storage->create([
      'type' => 'booking',
      'title' => DEMO_TITLE_PREFIX . ' — ' . $date . ' ' . $time,
      'uid' => 1,
      'field_space' => ['target_id' => $desk->id()],
      'field_booking_date' => $date,
      'field_time_slot' => $time,
      'field_duration' => $duration,
      'field_guest_names' => [],
      'field_status' => 'upcoming',
      'field_reference' => $reference,
      'field_price' => (string) $desk->get('field_price_label')->value,
      'field_payment_status' => 'not_applicable',
      'status' => 1,
    ])->save();
    $created[$date][] = $reference;
  }
}

foreach ($created as $date => $references) {
  echo $date . ': ' . count($references) . ' bookings, ' . reset($references) . ' → ' . end($references) . "\n";
}
