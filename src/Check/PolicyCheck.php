<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Cron\CronGate;
use Drupal\environment_guard\Marker\CloneMarker;
use Drupal\environment_guard\Policy\HttpMode;
use Drupal\environment_guard\Policy\MailMode;
use Drupal\environment_guard\Policy\PaymentMode;
use Drupal\environment_guard\Policy\Policy;
use Drupal\environment_guard\Policy\PolicyResolverInterface;

/**
 * Reports the policy in force and the weak spots in it.
 */
final class PolicyCheck implements CheckInterface {

  use StringTranslationTrait;

  /**
   * Constructs a PolicyCheck.
   *
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\environment_guard\Marker\CloneMarker $marker
   *   The clone marker, which says whether work outside core is held.
   * @param \Drupal\environment_guard\Cron\CronGate $cronGate
   *   The cron gate, which says whether cron jobs can be skipped or held.
   */
  public function __construct(
    protected PolicyResolverInterface $policies,
    protected CloneMarker $marker,
    protected CronGate $cronGate,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'policy';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Policy');
  }

  /**
   * {@inheritdoc}
   */
  public function run(): array {
    $policy = $this->policies->getActivePolicy();
    if ($policy === NULL) {
      return [
        new Finding('policy.production', Severity::Ok,
          $this->t('Production: nothing is enforced'),
          $this->t('On production Environment Guard changes no mail, outbound call, cron job, queue, payment gateway or webhook. It only reports.'),
        ),
      ];
    }
    $findings = [];
    $findings[] = new Finding('policy.summary', Severity::Info, $this->summary($policy));

    if ($policy->mail->isMisconfigured()) {
      $findings[] = new Finding('mail.reroute_without_address', Severity::Error,
        $this->t('Mail is set to reroute but no reroute address is configured, so all mail is blocked'),
        $this->t('Add at least one reroute address, or choose to block mail on purpose.'),
      );
    }
    elseif ($policy->mail->mode === MailMode::Allow) {
      $findings[] = new Finding('mail.allowed', Severity::Warning,
        $this->t('Mail is sent to real recipients from this %type environment', ['%type' => $policy->environment->type->label()]),
        $this->t('A copy of production holds real customer addresses. Reroute or block mail unless this environment is meant to email them.'),
      );
    }

    if ($policy->http->mode === HttpMode::Allow) {
      $findings[] = new Finding('http.allowed', Severity::Warning,
        $this->t("Outbound requests through Drupal's HTTP client are not filtered on this environment"),
        $this->t('List the hosts only production may call (payment, ERP and CRM endpoints) so a copy cannot reach them.'),
      );
    }
    elseif ($policy->http->mode === HttpMode::Denylist && $policy->http->denied->isEmpty()) {
      $findings[] = new Finding('http.denylist_empty', Severity::Warning,
        $this->t("No production-only hosts are listed, so every outbound call through Drupal's HTTP client is still allowed"),
        $this->t('Add the hosts of the systems only production may call.'),
      );
    }
    elseif ($policy->http->mode === HttpMode::Allowlist && $policy->http->allowed->isEmpty()) {
      $findings[] = new Finding('http.allowlist_empty', $policy->lockdown ? Severity::Info : Severity::Warning,
        $this->t('No hosts are allowed, so every outbound call through Drupal is refused'),
        $policy->lockdown
          ? $this->t('Add hosts the lockdown may call with <code>@setting</code>.', ['@setting' => "\$settings['environment_guard']['lockdown_allowed_hosts']"])
          : $this->t("That includes update checks and anything else called through Drupal's HTTP client. Add the hosts this environment needs."),
      );
    }
    if ($policy->http->mode !== HttpMode::Allow && ($unusable = $policy->http->denied->unusable())) {
      // The settings form refuses these, so they came from settings.php, an
      // edited export or drush config:set. Each names a system the policy
      // meant to keep a copy away from, and matches nothing.
      $findings[] = new Finding('http.denied_hosts_unusable', Severity::Error,
        $this->formatPlural(count($unusable), '1 refused host pattern is not valid, so the host it names can still be called', '@count refused host patterns are not valid, so the hosts they name can still be called'),
        $this->t('Not usable: %patterns. A pattern is a host name or IP address without a scheme, port or path, such as api.example.com, *.example.com or 10.0.0.0/8.', ['%patterns' => implode(', ', $unusable)]),
      );
    }
    if ($policy->http->mode === HttpMode::Allowlist && ($unusable = $policy->http->allowed->unusable())) {
      $findings[] = new Finding('http.allowed_hosts_unusable', Severity::Warning,
        $this->formatPlural(count($unusable), '1 allowed host pattern is not valid, so the host it names is refused', '@count allowed host patterns are not valid, so the hosts they name are refused'),
        $policy->lockdown
          ? $this->t('Not usable: %patterns, from <code>@setting</code>. A pattern is a host name or IP address without a scheme, port or path, such as api.example.com.', [
            '%patterns' => implode(', ', $unusable),
            '@setting' => "\$settings['environment_guard']['lockdown_allowed_hosts']",
          ])
          : $this->t('Not usable: %patterns. A pattern is a host name or IP address without a scheme, port or path, such as api.example.com, *.example.com or 10.0.0.0/8.', ['%patterns' => implode(', ', $unusable)]),
      );
    }

    if ($policy->payment->mode === PaymentMode::Allow) {
      $findings[] = new Finding('payment.allowed', Severity::Warning,
        $this->t('Payment gateways keep their stored mode on this environment'),
        $this->t('A copy of production stores live gateways. Force test mode unless this environment takes real payments.'),
      );
    }
    return $findings;
  }

  /**
   * One line describing the whole policy.
   */
  private function summary(Policy $policy): TranslatableMarkup {
    $mail = match ($policy->mail->effectiveMode()) {
      MailMode::Allow => $this->t('mail sent as addressed'),
      MailMode::Reroute => $this->formatPlural(count($policy->mail->rerouteTo), 'mail rerouted to 1 address', 'mail rerouted to @count addresses'),
      MailMode::Block => $this->t('mail blocked'),
    };
    $http = match ($policy->http->mode) {
      HttpMode::Allow => $this->t('all outbound hosts allowed'),
      // Counted without the patterns that match nothing, so the line does
      // not credit the policy with a host it does not refuse or allow.
      HttpMode::Denylist => $this->formatPlural(count($policy->http->deniedHosts) - count($policy->http->denied->unusable()), '1 outbound host pattern refused', '@count outbound host patterns refused'),
      HttpMode::Allowlist => $this->formatPlural(count($policy->http->allowedHosts) - count($policy->http->allowed->unusable()), 'only 1 outbound host pattern allowed', 'only @count outbound host patterns allowed'),
    };
    $cron = [];
    $held = $policy->cron->quarantineAfterClone && $this->marker->isUnacknowledged();
    if ($this->cronGate->filtersCronJobs()) {
      if ($policy->cron->exceptCore) {
        $cron[] = $this->t('cron jobs and queues outside core suspended');
      }
      elseif ($held) {
        $cron[] = $this->t('cron jobs and queues outside core held until the database move is acknowledged');
      }
      else {
        if (!$policy->cron->disabledModules->isEmpty()) {
          $cron[] = $this->t('cron jobs of @modules skipped', ['@modules' => implode(', ', $policy->cron->disabledModules->all())]);
        }
        if (!$policy->cron->disabledQueues->isEmpty()) {
          $cron[] = $this->t('queues @queues suspended', ['@queues' => implode(', ', $policy->cron->disabledQueues->all())]);
        }
      }
    }
    else {
      // The cron jobs do not pass through the gate (a replaced cron service,
      // Ultimate Cron): only the queues are suspended or held, and the line
      // says that cron jobs run wherever the policy meant to stop some.
      if ($policy->cron->exceptCore) {
        $cron[] = $this->t('queues outside core suspended');
      }
      elseif ($held) {
        $cron[] = $this->t('queues outside core held until the database move is acknowledged');
      }
      elseif (!$policy->cron->disabledQueues->isEmpty()) {
        $cron[] = $this->t('queues @queues suspended', ['@queues' => implode(', ', $policy->cron->disabledQueues->all())]);
      }
      if ($policy->cron->exceptCore || $held || !$policy->cron->disabledModules->isEmpty()) {
        $cron[] = $this->t('cron jobs run, because the cron runner on this site cannot be filtered');
      }
    }
    if (!$cron) {
      $cron[] = $this->t('all cron jobs and queues run');
    }
    $payment = match ($policy->payment->mode) {
      PaymentMode::Allow => $this->t('payment gateways unchanged'),
      PaymentMode::Test => $policy->payment->disableLiveCredentials ? $this->t('payment gateways in test mode, live-keyed ones disabled') : $this->t('payment gateways in test mode'),
      PaymentMode::Disable => $this->t('payment gateways disabled'),
    };
    $webhooks = $this->formatPlural(count($policy->webhooks->refusedRoutes->all()), '1 webhook route pattern refused', '@count webhook route patterns refused');
    return $this->t('@policy for %name: @mail; @http; @cron; @payment; @webhooks.', [
      '@policy' => $policy->lockdown ? $this->t('Lockdown policy') : $this->t('@type policy', ['@type' => $policy->environment->type->label()]),
      '%name' => $policy->environment->name,
      '@mail' => $mail,
      '@http' => $http,
      '@cron' => implode('; ', array_map('strval', $cron)),
      '@payment' => $payment,
      '@webhooks' => $webhooks,
    ]);
  }

}
