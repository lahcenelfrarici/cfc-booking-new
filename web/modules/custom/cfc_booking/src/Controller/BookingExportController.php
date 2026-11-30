<?php

namespace Drupal\cfc_booking\Controller;

use Drupal\cfc_booking\AvailabilityChecker;
use Drupal\Core\Controller\ControllerBase;
use Drupal\views\Views;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exports the Bookings admin view as a styled .xlsx file — the "Export"
 * link on /admin/content/bookings, so an admin (or the front-desk hostess)
 * can download the list ahead of time in a sheet that reads cleanly
 * without any extra formatting.
 *
 * Runs the same cfc_bookings view the page itself uses, with whatever
 * exposed filters (status/payment status/booker type/space) are currently
 * applied carried over from the query string — so clicking "Export" after
 * filtering to Journalist only exports Journalist bookings, matching
 * exactly what's on screen. Only the pager is lifted, so every matching
 * row is included instead of just the current page.
 */
class BookingExportController extends ControllerBase {

  const BRAND_COLOR = '9F5434';
  const ROW_TINT = 'FBF3EF';

  /**
   * Streams the filtered booking list as an .xlsx download.
   */
  public function export(Request $request): Response {
    $view = Views::getView('cfc_bookings');
    $view->setDisplay('page_1');
    $view->setExposedInput($request->query->all());
    $view->setItemsPerPage(0);
    $view->preExecute();
    $view->execute();

    $headers = ['Reference', 'Space', 'Date', 'Time', 'Status', 'Payment status', 'Amount', 'Currency', 'Guest names', 'Reserved by', 'Account type'];
    $rows = [];
    foreach ($view->result as $row) {
      $booking = $row->_entity;
      $space = $booking->get('field_space')->entity;
      $owner = $booking->getOwner();
      $guest_names = implode(', ', array_filter(array_map(
        static fn($item) => (string) $item->value,
        iterator_to_array($booking->get('field_guest_names'))
      )));
      $time_slot = (string) $booking->get('field_time_slot')->value;
      $duration = (string) $booking->get('field_duration')->value;

      $rows[] = [
        (string) $booking->get('field_reference')->value,
        $space ? $space->label() : '',
        (string) $booking->get('field_booking_date')->value,
        $time_slot && $duration ? AvailabilityChecker::formatTimeRange($time_slot, $duration) : $time_slot,
        (string) $booking->get('field_status')->value,
        (string) $booking->get('field_payment_status')->value,
        (string) $booking->get('field_amount')->value,
        (string) $booking->get('field_currency')->value,
        $guest_names,
        $owner ? $owner->getDisplayName() : '',
        $owner && $owner->hasField('field_account_type') ? (string) $owner->get('field_account_type')->value : '',
      ];
    }

    $spreadsheet = $this->buildSpreadsheet($headers, $rows);

    $temp_path = tempnam(sys_get_temp_dir(), 'cfc_booking_export_') . '.xlsx';
    (new Xlsx($spreadsheet))->save($temp_path);
    $content = file_get_contents($temp_path);
    unlink($temp_path);

    $response = new Response($content);
    $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $response->headers->set('Content-Disposition', 'attachment; filename="bookings-' . date('Y-m-d') . '.xlsx"');
    return $response;
  }

  /**
   * Builds the styled sheet: brand-colored header row, bordered cells and a
   * light alternating tint so a long list stays readable at a glance.
   */
  private function buildSpreadsheet(array $headers, array $rows): Spreadsheet {
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Bookings');

    $col_count = count($headers);
    $last_col = Coordinate::stringFromColumnIndex($col_count);

    foreach ($headers as $i => $label) {
      $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1) . '1', $label);
    }
    foreach ($rows as $row_i => $row) {
      foreach ($row as $col_i => $value) {
        $sheet->setCellValue(Coordinate::stringFromColumnIndex($col_i + 1) . ($row_i + 2), $value);
      }
    }

    $header_range = "A1:{$last_col}1";
    $sheet->getStyle($header_range)->applyFromArray([
      'font' => ['bold' => TRUE, 'color' => ['rgb' => 'FFFFFF'], 'name' => 'Arial', 'size' => 11],
      'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::BRAND_COLOR]],
      'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
    ]);
    $sheet->getRowDimension(1)->setRowHeight(22);

    $last_row = count($rows) + 1;
    if ($last_row > 1) {
      $data_range = "A2:{$last_col}{$last_row}";
      $sheet->getStyle($data_range)->applyFromArray([
        'font' => ['name' => 'Arial', 'size' => 10],
        'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
      ]);
      for ($row = 2; $row <= $last_row; $row++) {
        if ($row % 2 === 0) {
          $sheet->getStyle("A{$row}:{$last_col}{$row}")->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ROW_TINT]],
          ]);
        }
      }
    }

    $full_range = "A1:{$last_col}" . max($last_row, 1);
    $sheet->getStyle($full_range)->applyFromArray([
      'borders' => [
        'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D9CFC9']],
      ],
    ]);

    foreach (range(1, $col_count) as $col) {
      $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($col))->setAutoSize(TRUE);
    }
    $sheet->freezePane('A2');
    $sheet->setAutoFilter($header_range);

    return $spreadsheet;
  }

}
