<?php

namespace Drupal\cfc_booking\Controller;

use Drupal\cfc_booking\AvailabilityChecker;
use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Desk occupancy for reception: how many of the desks are booked and how
 * many are left, for the next 14 days and hour by hour for a chosen day,
 * with the list of that day's desk bookings.
 */
class DeskOccupancyController extends ControllerBase {

  public function __construct(
    protected AvailabilityChecker $availabilityChecker,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('cfc_booking.availability_checker'));
  }

  public function build(Request $request): array {
    $storage = $this->entityTypeManager()->getStorage('node');
    $desks = $storage->loadByProperties(['type' => 'space', 'field_machine_key' => 'desk']);
    $desk = reset($desks);
    if (!$desk instanceof NodeInterface) {
      return ['#markup' => '<p>' . $this->t('No Desk space found.') . '</p>'];
    }
    $capacity = $this->availabilityChecker->capacity($desk);

    $today = new \DateTimeImmutable('today');
    $date = (string) $request->query->get('date', '');
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: $today;
    $iso = $day->format('Y-m-d');

    return [
      '#attached' => ['library' => ['cfc_booking/admin_stats']],
      '#cache' => ['max-age' => 0],
      'wrapper' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['cfc-stats-scope']],
        'intro' => [
          '#markup' => '<p class="cfc-stats-intro">' . $this->t('The Media Hub has <strong>@count desks</strong>. Each desk booking takes one desk for its whole time slot; cancelled bookings are not counted.', ['@count' => $capacity]) . '</p>',
        ],
        'overview' => ['#markup' => Markup::create($this->buildOverview($desk, $today, $iso, $capacity))],
        'day' => ['#markup' => Markup::create($this->buildDay($desk, $day, $capacity))],
        'list' => ['#markup' => Markup::create($this->buildBookingList($desk, $iso))],
      ],
    ];
  }

  /**
   * Next 14 days: busiest moment of each day and desks left at that moment.
   */
  protected function buildOverview(NodeInterface $desk, \DateTimeImmutable $today, string $selected, int $capacity): string {
    $html = '<h2 class="cfc-occ-title">' . $this->t('Next 14 days') . '</h2>'
      . '<table class="cfc-stats-table"><thead><tr>'
      . '<th>' . $this->t('Date') . '</th>'
      . '<th>' . $this->t('Desks booked (busiest hour)') . '</th>'
      . '<th>' . $this->t('Desks left (busiest hour)') . '</th>'
      . '<th>' . $this->t('Status') . '</th>'
      . '</tr></thead><tbody>';

    for ($i = 0; $i < 14; $i++) {
      $day = $today->modify("+$i days");
      $iso = $day->format('Y-m-d');
      $hours = $this->availabilityChecker->hourlyOccupancy($desk, $iso);
      $open = array_filter($hours, static fn($h) => !$h['closed']);
      $peak = $open ? max(array_column($open, 'booked')) : 0;
      $full_hours = array_keys(array_filter($open, static fn($h) => $h['free'] === 0));

      if (!$open) {
        $status = '<span class="cfc-occ-badge is-closed">' . $this->t('Closed') . '</span>';
      }
      elseif (count($full_hours) === count($open)) {
        $status = '<span class="cfc-occ-badge is-full">' . $this->t('Full all day') . '</span>';
      }
      elseif ($full_hours) {
        $status = '<span class="cfc-occ-badge is-partial">' . $this->t('Full at @hours', ['@hours' => $this->formatHourRanges($full_hours)]) . '</span>';
      }
      else {
        $status = '<span class="cfc-occ-badge is-free">' . $this->t('Available') . '</span>';
      }

      $url = Url::fromRoute('cfc_booking.desk_occupancy', [], ['query' => ['date' => $iso]])->toString();
      $html .= '<tr' . ($iso === $selected ? ' class="is-selected"' : '') . '>'
        . '<td><a href="' . Html::escape($url) . '">' . Html::escape($day->format('D d/m/Y')) . '</a></td>'
        . '<td><strong>' . $peak . '</strong> / ' . $capacity . '</td>'
        . '<td>' . max(0, $capacity - $peak) . '</td>'
        . '<td>' . $status . '</td>'
        . '</tr>';
    }
    return $html . '</tbody></table>';
  }

  /**
   * One day, hour by hour: desks booked, desks left and a fill bar.
   */
  protected function buildDay(NodeInterface $desk, \DateTimeImmutable $day, int $capacity): string {
    $iso = $day->format('Y-m-d');
    $prev = Url::fromRoute('cfc_booking.desk_occupancy', [], ['query' => ['date' => $day->modify('-1 day')->format('Y-m-d')]])->toString();
    $next = Url::fromRoute('cfc_booking.desk_occupancy', [], ['query' => ['date' => $day->modify('+1 day')->format('Y-m-d')]])->toString();
    $action = Url::fromRoute('cfc_booking.desk_occupancy')->toString();

    $html = '<h2 class="cfc-occ-title">' . $this->t('Hour by hour: @date', ['@date' => $day->format('l d/m/Y')]) . '</h2>'
      . '<form class="cfc-occ-nav" method="get" action="' . Html::escape($action) . '">'
      . '<a class="button" href="' . Html::escape($prev) . '">&larr; ' . $this->t('Previous day') . '</a>'
      . '<input type="date" name="date" class="form-element cfc-occ-date" value="' . $iso . '" aria-label="' . $this->t('Date') . '">'
      . '<button type="submit" class="button button--primary">' . $this->t('Show') . '</button>'
      . '<a class="button" href="' . Html::escape($next) . '">' . $this->t('Next day') . ' &rarr;</a>'
      . '</form>'
      . '<table class="cfc-stats-table"><thead><tr>'
      . '<th>' . $this->t('Time') . '</th>'
      . '<th>' . $this->t('Desks booked') . '</th>'
      . '<th>' . $this->t('Desks left') . '</th>'
      . '<th class="cfc-occ-barcol">' . $this->t('Occupancy') . '</th>'
      . '</tr></thead><tbody>';

    foreach ($this->availabilityChecker->hourlyOccupancy($desk, $iso) as $hour => $row) {
      $end = sprintf('%02d:00', (int) substr($hour, 0, 2) + 1);
      if ($row['closed']) {
        $html .= '<tr><td>' . $hour . ' – ' . $end . '</td><td colspan="3"><span class="cfc-occ-badge is-closed">' . $this->t('Closed') . '</span></td></tr>';
        continue;
      }
      $percent = $capacity ? min(100, (int) round($row['booked'] / $capacity * 100)) : 0;
      $state = $row['free'] === 0 ? 'is-full' : ($percent >= 75 ? 'is-partial' : 'is-free');
      $left = $row['free'] === 0
        ? '<span class="cfc-occ-badge is-full">' . $this->t('FULL') . '</span>'
        : (string) $row['free'];
      $html .= '<tr>'
        . '<td>' . $hour . ' – ' . $end . '</td>'
        . '<td><strong>' . $row['booked'] . '</strong> / ' . $capacity . '</td>'
        . '<td>' . $left . '</td>'
        . '<td class="cfc-occ-barcol"><div class="cfc-occ-bar"><div class="cfc-occ-fill ' . $state . '" style="width:' . $percent . '%"></div></div></td>'
        . '</tr>';
    }
    return $html . '</tbody></table>';
  }

  /**
   * The day's desk bookings (not cancelled), earliest first.
   */
  protected function buildBookingList(NodeInterface $desk, string $iso): string {
    $storage = $this->entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()
      ->condition('type', 'booking')
      ->condition('field_space', $desk->id())
      ->condition('field_booking_date', $iso)
      ->condition('field_status', 'cancelled', '<>')
      ->sort('field_time_slot', 'ASC')
      ->accessCheck(FALSE)
      ->execute();

    $html = '<h2 class="cfc-occ-title">' . $this->t('Desk bookings on this day (@count)', ['@count' => count($ids)]) . '</h2>';
    if (!$ids) {
      return $html . '<p class="cfc-stats-intro">' . $this->t('No desk booking on this day.') . '</p>';
    }

    $html .= '<table class="cfc-stats-table"><thead><tr>'
      . '<th>' . $this->t('Reference') . '</th>'
      . '<th>' . $this->t('Time') . '</th>'
      . '<th>' . $this->t('Reserved by') . '</th>'
      . '<th>' . $this->t('Status') . '</th>'
      . '<th>' . $this->t('Arrival') . '</th>'
      . '</tr></thead><tbody>';
    foreach ($storage->loadMultiple($ids) as $booking) {
      $owner = $booking->getOwner();
      $time = (string) $booking->get('field_time_slot')->value;
      $duration = (string) $booking->get('field_duration')->value;
      $checked_in = $booking->hasField('field_checked_in_at') ? $booking->get('field_checked_in_at')->value : NULL;
      $html .= '<tr>'
        . '<td><a href="' . Html::escape($booking->toUrl('edit-form')->toString()) . '">' . Html::escape((string) $booking->get('field_reference')->value) . '</a></td>'
        . '<td>' . Html::escape($time && $duration ? AvailabilityChecker::formatTimeRange($time, $duration) : $time) . '</td>'
        . '<td>' . Html::escape($owner ? $owner->getDisplayName() : '') . '</td>'
        . '<td>' . Html::escape((string) $booking->get('field_status')->value) . '</td>'
        . '<td>' . ($checked_in ? Html::escape(date('H:i', (int) $checked_in)) : '—') . '</td>'
        . '</tr>';
    }
    return $html . '</tbody></table>';
  }

  /**
   * ["09:00", "10:00", "14:00"] → "09:00–11:00, 14:00–15:00".
   */
  protected function formatHourRanges(array $hours): string {
    $ranges = [];
    $start = $prev = NULL;
    foreach ($hours as $hour) {
      $h = (int) substr($hour, 0, 2);
      if ($start !== NULL && $h === $prev + 1) {
        $prev = $h;
        continue;
      }
      if ($start !== NULL) {
        $ranges[] = sprintf('%02d:00–%02d:00', $start, $prev + 1);
      }
      $start = $prev = $h;
    }
    if ($start !== NULL) {
      $ranges[] = sprintf('%02d:00–%02d:00', $start, $prev + 1);
    }
    return implode(', ', $ranges);
  }

}
