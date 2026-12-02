<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Policy\PolicyResolverInterface;

/**
 * Reports where enforcement cannot reach, given the modules installed.
 */
final class IntegrationCheck implements CheckInterface {

  use StringTranslationTrait;

  /**
   * Constructs an IntegrationCheck.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param bool $cronGuardAttached
   *   Whether the cron service received the filtering module handler; the
   *   environment_guard.cron_guard_attached container parameter.
   */
  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
    protected PolicyResolverInterface $policies,
    protected bool $cronGuardAttached,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'integration';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Coverage');
  }

  /**
   * {@inheritdoc}
   */
  public function run(): array {
    $policy = $this->policies->getActivePolicy();
    if ($policy === NULL) {
      return [];
    }
    $findings = [];
    // Two things depend on filtering hook_cron(): the modules the policy
    // lists, and the hold on everything outside core after a database copy,
    // which is on unless the policy turns it off.
    $listed = !$policy->cron->disabledModules->isEmpty();
    $holds = $policy->cron->quarantineAfterClone;
    if (!$this->cronGuardAttached) {
      $severity = match (TRUE) {
        $listed => Severity::Error,
        $holds => Severity::Warning,
        default => Severity::Info,
      };
      $findings[] = new Finding('integration.cron_not_attached', $severity,
        $this->t("Cron jobs cannot be skipped or held: the cron service is not core's"),
        $this->t('Another module replaced the cron service, so hook_cron() implementations cannot be filtered: listed modules are not skipped, and cron jobs are not held after a database copy. Queue suspension still works.'),
      );
    }
    if ($this->moduleHandler->moduleExists('ultimate_cron')) {
      $findings[] = new Finding('integration.ultimate_cron', $listed || $holds ? Severity::Warning : Severity::Info,
        $this->t('Ultimate Cron runs cron jobs itself'),
        $this->t("Its jobs call each module's hook_cron() directly, so neither per-module skipping nor the hold after a database copy applies to them; disable those jobs in Ultimate Cron on this environment. Queue suspension still works."),
      );
    }
    if ($this->moduleHandler->moduleExists('symfony_mailer') && !$this->moduleHandler->moduleExists('mailer_transport')) {
      $findings[] = new Finding('integration.symfony_mailer', Severity::Warning,
        $this->t('Some symfony_mailer emails may not be guarded'),
        $this->t('Mail through its legacy path is guarded in hook_mail_alter(). Its native emails are guarded only when its transports dispatch Symfony Mailer events, as symfony_mailer 2.x does with its Mailer Transport module enabled.'),
      );
    }
    if ($this->moduleHandler->moduleExists('queue_mail')) {
      $findings[] = new Finding('integration.queue_mail', Severity::Info,
        $this->t('Queue Mail is installed: queued mail is checked when it is sent'),
        $this->t('Queue Mail stores messages before Environment Guard sees them and sends them later without hook_mail_alter(). Environment Guard applies the policy in hook_queue_mail_send_alter(), which its worker runs before each send, so mail queued on another environment is checked here too.'),
      );
    }
    if ($this->moduleHandler->moduleExists('mailgun')) {
      $findings[] = new Finding('integration.mailgun', Severity::Info,
        $this->t("Mailgun is installed: its send queue is checked when items are sent"),
        $this->t("Mailgun's queue holds messages already in Mailgun's format, sent through its SDK without hook_mail_alter(). Environment Guard applies the policy to each item in the @queue queue before Mailgun's worker sends it.", ['@queue' => 'mailgun_send_mail']),
      );
    }
    if ($this->moduleHandler->moduleExists('advancedqueue')) {
      $findings[] = new Finding('integration.advancedqueue', Severity::Info,
        $this->t('Advanced Queue jobs are held with the other queues'),
        $this->t('Jobs in a suspended queue ID, in lockdown, and while a database copy is unacknowledged go back to their queue, and the run (cron or <code>@command</code>) stops with a message.', ['@command' => 'drush advancedqueue:queue:process']),
      );
    }
    if ($this->moduleHandler->moduleExists('search_api_solr')) {
      $findings[] = new Finding('integration.search_api_solr', Severity::Warning,
        $this->t("Search API Solr is not covered by outbound filtering"),
        $this->t("It talks to Solr through its own HTTP client, so a copy can index into, or delete from, production's Solr core. Point this environment's Solr servers at their own core in settings.php, for example <code>@code</code>.", [
          '@code' => "\$config['search_api.server.SERVER']['backend_config']['connector_config']['core'] = 'copy';",
        ]),
      );
    }
    if ($this->moduleHandler->moduleExists('commerce_stripe')) {
      $findings[] = new Finding('integration.commerce_stripe', Severity::Info,
        $this->t('Commerce Stripe is not covered by outbound filtering'),
        $this->t("The Stripe library uses its own HTTP client, so denying the Stripe API host does nothing. Payment gateways are guarded by the payment override instead: test mode, and disabled with blank credentials when the key is live."),
      );
    }
    if ($this->moduleHandler->moduleExists('s3fs')) {
      $findings[] = new Finding('integration.s3fs', Severity::Warning,
        $this->t('S3 File System is not covered by outbound filtering'),
        $this->t("The AWS SDK uses its own HTTP client, so a copy can write to or delete from production's bucket. Give this environment its own bucket, or read-only credentials, in settings.php."),
      );
    }
    if ($this->moduleHandler->moduleExists('reroute_email')) {
      $findings[] = new Finding('integration.reroute_email', Severity::Info,
        $this->t('reroute_email is also installed'),
        $this->t("Environment Guard runs after it. Mail it rerouted to an address Environment Guard allows is left alone; otherwise Environment Guard applies its own policy and keeps reroute_email's record of the original recipients."),
      );
    }
    return $findings;
  }

}
