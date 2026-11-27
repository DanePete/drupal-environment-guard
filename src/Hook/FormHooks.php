<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Hook;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use Drupal\environment_guard\Policy\PolicyResolverInterface;

/**
 * Form hook implementations.
 */
final class FormHooks {

  use StringTranslationTrait;

  /**
   * Constructs a FormHooks object.
   *
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    protected PolicyResolverInterface $policies,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_form_BASE_FORM_ID_alter() for commerce_payment_gateway_form.
   *
   * The edit form shows stored values (it loads without overrides), so an
   * administrator would otherwise see "Live" on a copy where checkout runs
   * the gateway in test mode or not at all.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  #[Hook('form_commerce_payment_gateway_form_alter')]
  public function paymentGatewayFormAlter(array &$form, FormStateInterface $form_state): void {
    $form['#cache']['contexts'][] = 'environment_guard_environment';
    $policy = $this->policies->getActivePolicy();
    $form_object = $form_state->getFormObject();
    if ($policy === NULL || !$form_object instanceof EntityFormInterface) {
      return;
    }
    // What a person submits here was loaded without the override, so it is
    // deliberate and must not be mistaken for the override being saved.
    $form['#entity_builders'][] = [PaymentGatewayOverrides::class, 'trustSubmitted'];
    $stored = $form_object->getEntity();
    if (!$stored instanceof ConfigEntityInterface || $stored->isNew()) {
      return;
    }
    $effective = $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($stored->id());
    if (!$effective instanceof ConfigEntityInterface) {
      return;
    }
    $stored_configuration = $stored->get('configuration');
    $effective_configuration = $effective->get('configuration');
    $stored_mode = is_array($stored_configuration) ? ($stored_configuration['mode'] ?? '') : '';
    $effective_mode = is_array($effective_configuration) ? ($effective_configuration['mode'] ?? '') : '';
    $args = ['%environment' => $policy->environment->name];
    $blanked = self::blanked(is_array($stored_configuration) ? $stored_configuration : [], is_array($effective_configuration) ? $effective_configuration : []);
    if (!$effective->status() && $blanked) {
      $message = $this->t('On the %environment environment Environment Guard disables this gateway and blanks its credentials, so no operation (refunds, captures, saved cards, recurring charges) reaches the provider. The form shows the stored settings, which apply on production.', $args);
    }
    elseif ($stored->status() && !$effective->status()) {
      $message = $this->t('On the %environment environment Environment Guard disables this gateway. The form shows the stored settings, which apply on production.', $args);
    }
    elseif ($stored_mode !== $effective_mode) {
      $message = $this->t('On the %environment environment Environment Guard runs this gateway in test mode. The form shows the stored settings, which apply on production.', $args);
    }
    else {
      return;
    }
    $form['environment_guard_notice'] = [
      '#theme' => 'status_messages',
      '#message_list' => ['warning' => [$message]],
      '#status_headings' => ['warning' => $this->t('Warning message')],
      '#weight' => -100,
    ];
  }

  /**
   * Whether a stored string value is blank in the effective configuration.
   *
   * @param array<mixed> $stored
   *   The stored plugin configuration.
   * @param array<mixed> $effective
   *   The effective plugin configuration.
   */
  private static function blanked(array $stored, array $effective): bool {
    foreach ($stored as $key => $value) {
      if (is_array($value) && is_array($effective[$key] ?? NULL) && self::blanked($value, $effective[$key])) {
        return TRUE;
      }
      if (is_string($value) && $value !== '' && ($effective[$key] ?? NULL) === '') {
        return TRUE;
      }
    }
    return FALSE;
  }

}
