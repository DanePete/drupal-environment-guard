<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\environment_guard\Activity\ActivityRecorder;

/**
 * Confirms clearing the activity counters.
 */
final class ActivityResetForm extends ConfirmFormBase {

  /**
   * Constructs an ActivityResetForm.
   *
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   */
  public function __construct(
    protected ActivityRecorder $activity,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'environment_guard_activity_reset';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Reset the Environment Guard activity counters?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('The counts of blocked mail, outbound requests, cron jobs, queues and webhooks start again from zero. The log is not affected.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Reset');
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
    $this->activity->reset();
    $this->messenger()->addStatus($this->t('The activity counters were reset.'));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
