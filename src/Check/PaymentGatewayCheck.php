<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use Drupal\environment_guard\Policy\PolicyResolverInterface;

/**
 * Reports what every Commerce payment gateway can do on this environment.
 *
 * Judged on the effective configuration: the stored values, Key module
 * overrides and settings.php $config lines, which the override also
 * neutralizes. A live-format credential anywhere outside production is a
 * danger even when the guard disables the gateway and blanks the key: the
 * key itself is on this copy, readable and exportable, and the check is
 * there to make someone replace it.
 */
final class PaymentGatewayCheck implements CheckInterface {

  use StringTranslationTrait;

  /**
   * Constructs a PaymentGatewayCheck.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\environment_guard\Payment\PaymentGatewayOverrides|null $overrides
   *   The gateway override; NULL without Commerce Payment.
   */
  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PolicyResolverInterface $policies,
    protected ?PaymentGatewayOverrides $overrides = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'payment';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Payment gateways');
  }

  /**
   * {@inheritdoc}
   */
  public function run(): array {
    if (!$this->moduleHandler->moduleExists('commerce_payment') || !$this->entityTypeManager->hasDefinition('commerce_payment_gateway')) {
      return [];
    }
    $policy = $this->policies->getActivePolicy();
    $findings = [];
    /** @var \Drupal\Core\Config\Entity\ConfigEntityInterface[] $gateways */
    $gateways = $this->entityTypeManager->getStorage('commerce_payment_gateway')->loadMultiple();
    foreach ($gateways as $id => $gateway) {
      $configuration = $gateway->get('configuration');
      $mode = is_array($configuration) && is_string($configuration['mode'] ?? NULL) ? $configuration['mode'] : '';
      $enabled = $gateway->status();
      $args = ['%gateway' => (string) $gateway->label(), '%mode' => $mode ?: '-'];

      if ($policy === NULL) {
        if ($enabled && $mode === 'test' && !self::isManual($gateway)) {
          $findings[] = new Finding('payment.test_on_production', Severity::Warning,
            $this->t('%gateway is enabled in test mode on production', $args),
            $this->t('Customers cannot pay with it.'),
          );
        }
        continue;
      }

      $inspection = $this->overrides?->inspect((string) $id);
      $handling = $inspection['handling'] ?? PaymentGatewayOverrides::KEEP;
      if ($inspection !== NULL && $inspection['settings'] !== NULL) {
        $findings[] = $this->settingsFinding($inspection, $args);
      }
      $in_force = [];
      $masked = [];
      foreach ($inspection['live'] ?? [] as $match) {
        if ($match['source'] === 'stored' && self::masked($match, $inspection)) {
          $masked[] = $match;
        }
        else {
          $in_force[] = $match;
        }
      }
      foreach ($in_force as $match) {
        $findings[] = $this->liveFinding($match, $handling, $args);
      }
      foreach ($masked as $match) {
        $findings[] = new Finding('payment.live_credentials_masked', Severity::Warning,
          $this->t('%gateway stores a live-format credential (%prefix at %path) that settings.php or the Key module replaces here', $args + [
            '%prefix' => $match['prefix'],
            '%path' => 'configuration.' . $match['path'],
          ]),
          $this->t('Checkout uses the replacement, but the live key is still in this copy of the database and in its configuration exports.'),
        );
      }

      if (self::isManual($gateway)) {
        // Manual gateways contact no payment provider; there is no live mode.
        $findings[] = new Finding('payment.manual', Severity::Ok, $enabled
          ? $this->t('%gateway is a manual gateway and is left as it is', $args)
          : $this->t('%gateway is a manual gateway and is disabled', $args));
        continue;
      }
      if ($enabled && !in_array($mode, PaymentGatewayOverrides::TEST_MODES, TRUE)) {
        $findings[] = new Finding('payment.live_outside_production', Severity::Error,
          $this->t('%gateway is enabled in %mode mode outside production', $args),
          $this->t('Real payments can be taken on this copy. The payment policy for this environment keeps the stored mode.'),
        );
      }
      elseif ($enabled && !$in_force) {
        $findings[] = new Finding('payment.test', Severity::Ok, $this->t('%gateway runs in %mode mode', $args));
      }
      elseif (!$enabled && $handling === PaymentGatewayOverrides::DISABLE && !$in_force) {
        $findings[] = new Finding('payment.disabled', Severity::Ok,
          $this->t('%gateway is disabled and its credentials are blanked on this environment', $args),
          $this->t('Refunds, captures, saved cards and recurring charges cannot reach the provider from here.'),
        );
      }
    }
    return $findings;
  }

  /**
   * A finding for a live-format credential that is in force.
   *
   * @param array{path: string, label: string, prefix: string, source: string} $match
   *   The match.
   * @param string $handling
   *   What the override does with the gateway.
   * @param array<string, string> $args
   *   Translation arguments.
   */
  private function liveFinding(array $match, string $handling, array $args): Finding {
    $args += [
      '%prefix' => $match['prefix'],
      '%path' => 'configuration.' . $match['path'],
      '%source' => match ($match['source']) {
        'settings.php' => 'settings.php',
        'key' => (string) $this->t('the Key module'),
        default => (string) $this->t('the stored configuration'),
      },
    ];
    $title = $this->t('%gateway has a live-format credential (%prefix at %path, from %source)', $args);
    if ($handling === PaymentGatewayOverrides::DISABLE) {
      return new Finding('payment.live_credentials', Severity::Error, $title,
        $this->t('Environment Guard disables the gateway and blanks its credentials here, so nothing reaches the provider, but the live key is on this copy: replace it with a test key, ideally through settings.php or the Key module, so the copy never holds it.'),
      );
    }
    return new Finding('payment.live_credentials', Severity::Error, $title,
      $this->t('Some gateways charge real cards with a live key even in test mode. Turn on "Disable gateways whose credentials look live" or replace the key with a test key.'),
    );
  }

  /**
   * A finding for a gateway that settings.php configures.
   *
   * @param array{settings: array<mixed>|null, live: list<array{path: string, label: string, prefix: string, source: string}>, handling: string, status: bool} $inspection
   *   The override's inspection.
   * @param array<string, string> $args
   *   Translation arguments.
   */
  private function settingsFinding(array $inspection, array $args): Finding {
    $settings = $inspection['settings'] ?? [];
    $settings_mode = is_string($settings['configuration']['mode'] ?? NULL) ? $settings['configuration']['mode'] : NULL;
    $live = array_filter($inspection['live'], static fn (array $match): bool => $match['source'] === 'settings.php');
    $enables = !empty($settings['status']) && $inspection['handling'] === PaymentGatewayOverrides::DISABLE;
    $dangerous = $live || $enables || ($settings_mode !== NULL && !in_array($settings_mode, PaymentGatewayOverrides::TEST_MODES, TRUE));
    $args['@config'] = '$config';
    return new Finding('payment.settings_override', $dangerous ? Severity::Error : Severity::Warning,
      $dangerous
        ? $this->t('A settings.php <code>@config</code> line would make %gateway reach the live provider; Environment Guard overrules it here', $args)
        : $this->t('A settings.php <code>@config</code> line configures %gateway; it runs in %mode mode here', $args),
      $dangerous
        ? $this->t('The line sets a live-format credential, a live mode or enables a gateway the guard disables. Settings lines usually win over modules; for payment gateways Environment Guard removes what it overrules. Fix the line so it is safe without the guard.')
        : $this->t('Settings lines win over modules; Environment Guard still removes anything that would make the gateway live.'),
    );
  }

  /**
   * Whether a stored live value is replaced by another layer.
   *
   * @param array{path: string, source: string} $match
   *   The match.
   * @param array{configuration: array<mixed>, stored: array<mixed>}|null $inspection
   *   The override's inspection.
   */
  private static function masked(array $match, ?array $inspection): bool {
    if ($inspection === NULL) {
      return FALSE;
    }
    $path = explode('.', $match['path']);
    $stored = $inspection['stored']['configuration'] ?? [];
    $stored_value = is_array($stored) ? NestedArray::getValue($stored, $path) : NULL;
    return NestedArray::getValue($inspection['configuration'], $path) !== $stored_value;
  }

  /**
   * Whether a gateway entity uses a manual (no provider) plugin.
   */
  private static function isManual(object $gateway): bool {
    if (!method_exists($gateway, 'getPluginId') || !method_exists($gateway, 'getPlugin')) {
      return FALSE;
    }
    return is_a($gateway->getPlugin(), 'Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\ManualPaymentGatewayInterface');
  }

}
