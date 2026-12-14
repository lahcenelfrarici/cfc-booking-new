<?php

namespace Drupal\cfc_booking;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;

/**
 * Generates sequential booking references: RES-YYYY-0001, RES-YYYY-0002…
 *
 * One counter per year (kept in key-value storage), so the first booking
 * of a new year starts again at 0001. A lock keeps two simultaneous
 * bookings from getting the same number. References created before this
 * (random RES-YYYY-NNNN) are kept as they are; a number one of them
 * already uses is skipped so no reference is ever duplicated.
 */
class ReferenceGenerator {

  protected const LOCK_NAME = 'cfc_booking_reference';
  protected const COLLECTION = 'cfc_booking.reference_counter';

  public function __construct(
    protected LockBackendInterface $lock,
    protected KeyValueFactoryInterface $keyValue,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns the next free reference for the current year.
   */
  public function next(): string {
    $year = date('Y');

    $acquired = $this->lock->acquire(self::LOCK_NAME);
    for ($i = 0; !$acquired && $i < 10; $i++) {
      $this->lock->wait(self::LOCK_NAME, 1);
      $acquired = $this->lock->acquire(self::LOCK_NAME);
    }
    if (!$acquired) {
      throw new \RuntimeException('Could not acquire the booking reference lock.');
    }

    try {
      $store = $this->keyValue->get(self::COLLECTION);
      $number = (int) $store->get($year, 0);
      do {
        $number++;
        $reference = sprintf('RES-%s-%04d', $year, $number);
      } while ($this->exists($reference));
      $store->set($year, $number);
      return $reference;
    }
    finally {
      $this->lock->release(self::LOCK_NAME);
    }
  }

  /**
   * Whether a booking already uses this reference.
   */
  protected function exists(string $reference): bool {
    return (bool) $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'booking')
      ->condition('field_reference', $reference)
      ->count()
      ->execute();
  }

}
