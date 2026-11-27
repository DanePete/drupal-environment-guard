<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\environment_guard\Marker\CloneMarker;

/**
 * Confirms that a database move has been dealt with.
 */
final class AcknowledgeForm extends ConfirmFormBase {

  /**
   * Constructs an AcknowledgeForm.
   *
   * @param \Drupal\environment_guard\Marker\CloneMarker $marker
   *   The clone marker.
   */
  public function __construct(
    protected CloneMarker $marker,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'environment_guard_acknowledge';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Has the copied database been dealt with?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('This records the current environment in the database and removes the warning. Rebuild caches and check queued work first.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Acknowledge');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('environment_guard.report');
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->marker->update();
    $this->marker->acknowledge();
    $this->messenger()->addStatus($this->t('The database move was acknowledged. Cron jobs and queues held after the copy resume.'));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
