<?php

namespace Drupal\cfc_booking\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Records (or undoes) a visitor's arrival on the day of their booking.
 *
 * Used by the reception from the Bookings admin list: search the booking by
 * the last 4 digits of its reference, then "Mark as arrived".
 */
class CheckInController extends ControllerBase {

  /**
   * Marks the booking as arrived, now.
   */
  public function checkIn(NodeInterface $node): RedirectResponse {
    $this->assertBooking($node);
    if ($node->get('field_status')->value === 'cancelled') {
      $this->messenger()->addError($this->t('@ref is cancelled: arrival not recorded.', ['@ref' => $node->get('field_reference')->value]));
    }
    elseif (!$node->get('field_checked_in_at')->value) {
      $node->set('field_checked_in_at', \Drupal::time()->getRequestTime());
      $node->save();
      $this->messenger()->addStatus($this->t('@ref: arrival recorded.', ['@ref' => $node->get('field_reference')->value]));
    }
    return $this->backToList();
  }

  /**
   * Removes a recorded arrival (wrong click).
   */
  public function undo(NodeInterface $node): RedirectResponse {
    $this->assertBooking($node);
    $node->set('field_checked_in_at', NULL);
    $node->save();
    $this->messenger()->addStatus($this->t('@ref: arrival removed.', ['@ref' => $node->get('field_reference')->value]));
    return $this->backToList();
  }

  /**
   * 404 for anything that is not a booking.
   */
  protected function assertBooking(NodeInterface $node): void {
    if ($node->bundle() !== 'booking' || !$node->hasField('field_checked_in_at')) {
      throw new NotFoundHttpException();
    }
  }

  /**
   * The Bookings list; the ?destination= query (the filtered list the
   * click came from) takes over automatically when present.
   */
  protected function backToList(): RedirectResponse {
    return new RedirectResponse(Url::fromRoute('view.cfc_bookings.page_1')->toString());
  }

}
