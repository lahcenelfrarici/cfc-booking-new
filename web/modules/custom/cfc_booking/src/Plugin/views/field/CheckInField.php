<?php

namespace Drupal\cfc_booking\Plugin\views\field;

use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;

/**
 * "Arrival" column of the Bookings admin list.
 *
 * Not arrived yet: a "Mark as arrived" button. Arrived: "✓ Arrived at
 * HH:MM" plus a small "Undo" link, for a click made by mistake. Cancelled
 * bookings show a dash. Both links go back to the same filtered list.
 */
#[ViewsField("cfc_booking_check_in")]
class CheckInField extends FieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public function query() {
    // Computed from the loaded node: nothing to add to the query.
  }

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $node = $values->_entity;
    if (!$node instanceof NodeInterface || !$node->hasField('field_checked_in_at')) {
      return '';
    }
    if ($node->get('field_status')->value === 'cancelled') {
      return '—';
    }

    $destination = \Drupal::destination()->getAsArray();
    $checked_in_at = $node->get('field_checked_in_at')->value;

    if (!$checked_in_at) {
      $url = Url::fromRoute('cfc_booking.check_in', ['node' => $node->id()], ['query' => $destination]);
      $url->setOption('attributes', ['class' => ['button', 'button--small', 'button--primary']]);
      return Link::fromTextAndUrl($this->t('Mark as arrived'), $url)->toRenderable();
    }

    $undo_url = Url::fromRoute('cfc_booking.check_in_undo', ['node' => $node->id()], ['query' => $destination]);
    return [
      '#type' => 'inline_template',
      '#template' => '<strong style="color:#0F6E56">✓ {{ label }}</strong><br><small>{{ undo }}</small>',
      '#context' => [
        'label' => $this->t('Arrived at @time', [
          '@time' => \Drupal::service('date.formatter')->format((int) $checked_in_at, 'custom', 'H:i'),
        ]),
        'undo' => Link::fromTextAndUrl($this->t('Undo'), $undo_url)->toRenderable(),
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

}
