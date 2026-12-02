<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Check\CheckRunner;
use Drupal\environment_guard\Check\Finding;
use Drupal\environment_guard\Check\Severity;
use Drupal\environment_guard\Cron\CronGate;
use Drupal\environment_guard\Environment\Detection;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Marker\CloneMarker;
use Drupal\environment_guard\Policy\HttpMode;
use Drupal\environment_guard\Policy\MailMode;
use Drupal\environment_guard\Policy\PaymentMode;
use Drupal\environment_guard\Policy\Policy;
use Drupal\environment_guard\Policy\PolicyResolverInterface;

/**
 * The Environment Guard report.
 */
final class ReportController extends ControllerBase {

  /**
   * Constructs a ReportController.
   *
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\environment_guard\Check\CheckRunner $checkRunner
   *   The check runner.
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   * @param \Drupal\environment_guard\Marker\CloneMarker $marker
   *   The clone marker.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Drupal\environment_guard\Cron\CronGate $cronGate
   *   The cron gate, which says whether cron jobs can be skipped or held.
   */
  public function __construct(
    protected EnvironmentResolverInterface $environmentResolver,
    protected PolicyResolverInterface $policies,
    protected CheckRunner $checkRunner,
    protected ActivityRecorder $activity,
    protected CloneMarker $marker,
    protected DateFormatterInterface $dateFormatter,
    protected CronGate $cronGate,
  ) {}

  /**
   * Builds the report.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function report(): array {
    $detection = $this->environmentResolver->getDetection();
    $policy = $this->policies->getActivePolicy();
    $findings = $this->checkRunner->run();
    $can_administer = $this->currentUser()->hasPermission('administer environment guard');

    $build = [
      '#attached' => ['library' => ['environment_guard/admin']],
      // Reflects the live state of this process and database: never cached.
      '#cache' => ['max-age' => 0],
    ];
    $build['summary'] = $this->summary($detection, $policy, $findings, $can_administer);
    $build['findings'] = $this->findings($findings);
    $build['policy'] = $this->policyTable($policy);
    $build['activity'] = $this->activityTable($policy, $can_administer);
    $build['detection'] = $this->detectionDetails($detection);
    return $build;
  }

  /**
   * The summary at the top.
   *
   * @param \Drupal\environment_guard\Environment\Detection $detection
   *   The detection.
   * @param \Drupal\environment_guard\Policy\Policy|null $policy
   *   The policy in force.
   * @param list<\Drupal\environment_guard\Check\Finding> $findings
   *   The findings.
   * @param bool $can_administer
   *   Whether the user may change settings.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function summary(Detection $detection, ?Policy $policy, array $findings, bool $can_administer): array {
    $environment = $detection->environment;
    $worst = CheckRunner::worst($findings);
    $errors = count(array_filter($findings, static fn (Finding $f): bool => $f->severity === Severity::Error));
    $warnings = count(array_filter($findings, static fn (Finding $f): bool => $f->severity === Severity::Warning));

    $policy_label = match (TRUE) {
      $policy === NULL => $this->t('None: production is never changed'),
      $policy->lockdown => $this->t('Lockdown: the environment is unknown'),
      default => $this->t('@type policy', ['@type' => $environment->type->label()]),
    };
    $source = $environment->source === 'settings' ? 'settings.php' : $environment->source;
    foreach ($this->environmentResolver->getDetectors() as $detector) {
      if ($detector->id() === $environment->source) {
        $source = $detector->label();
      }
    }
    if ($environment->source === 'fallback') {
      $source = (string) $this->t('Nothing; the fallback applies');
    }

    $identified = $environment->variable !== '' ? $source . ' (' . $environment->variable . ')' : $source;
    $rows = [
      [$this->t('Environment'), ['data' => ['#plain_text' => $environment->name]]],
      [$this->t('Type'), $environment->type->label()],
      [$this->t('Identified by'), ['data' => ['#plain_text' => $identified]]],
      [$this->t('Policy in force'), $policy_label],
      [
        $this->t('Check result'),
        [
          'data' => $this->severityBadge($worst, $this->t('@severity: @dangers, @warnings', [
            '@severity' => $worst->label(),
            '@dangers' => $this->formatPlural($errors, '1 danger', '@count dangers'),
            '@warnings' => $this->formatPlural($warnings, '1 warning', '@count warnings'),
          ])),
        ],
      ],
    ];
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['environment-guard-summary']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('This site')],
      'table' => $this->scrollable([
        '#type' => 'table',
        '#rows' => array_map(fn (array $row): array => [$this->rowHeader($row[0]), $row[1]], $rows),
        '#attributes' => ['class' => ['environment-guard-summary__table']],
      ], $this->t('This site')),
    ];
    $links = [];
    if ($can_administer) {
      $links[] = $this->link($this->t('Change the policy'), 'environment_guard.settings');
      if ($this->marker->isFromElsewhere() || $this->marker->getLastMove() !== NULL) {
        $links[] = $this->link($this->t('Acknowledge the database move'), 'environment_guard.acknowledge');
      }
    }
    if ($links) {
      $build['links'] = [
        '#theme' => 'item_list',
        '#items' => $links,
        '#attributes' => ['class' => ['environment-guard-summary__links']],
      ];
    }
    return $build;
  }

  /**
   * The findings table.
   *
   * @param list<\Drupal\environment_guard\Check\Finding> $findings
   *   The findings.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function findings(array $findings): array {
    $rows = [];
    $labels = [];
    foreach ($this->checkRunner->getChecks() as $check) {
      $labels[$check->id()] = $check->label();
    }
    foreach ($findings as $finding) {
      $text = ['title' => ['#markup' => $finding->title]];
      if ($finding->description) {
        $text['description'] = [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#attributes' => ['class' => ['environment-guard-finding__description']],
          '#value' => $finding->description,
        ];
      }
      $rows[] = [
        'class' => ['environment-guard-finding', 'environment-guard-finding--' . $finding->severity->value],
        'data' => [
          ['data' => $this->severityBadge($finding->severity, $finding->severity->label())],
          $labels[$finding->check] ?? $finding->check,
          ['data' => $text],
        ],
      ];
    }
    return [
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Post-clone check')],
      'help' => ['#markup' => '<p>' . $this->t('The same check runs with <code>drush environment-guard:check</code>, which exits non-zero on any danger.') . '</p>'],
      'table' => $this->scrollable([
        '#type' => 'table',
        '#header' => [$this->t('Severity'), $this->t('Area'), $this->t('Finding')],
        '#rows' => $rows,
        '#empty' => $this->t('Nothing to report.'),
        '#attributes' => ['class' => ['environment-guard-findings']],
      ], $this->t('Post-clone check')),
    ];
  }

  /**
   * The policy in force, control by control.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function policyTable(?Policy $policy): array {
    $build = [
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Policy in force')],
    ];
    if ($policy === NULL) {
      $build['text'] = [
        '#markup' => '<p>' . $this->t('This is production. Environment Guard changes nothing here; it only reports.') . '</p>',
      ];
      return $build;
    }

    $mail = match ($policy->mail->effectiveMode()) {
      MailMode::Allow => $this->t('Sent as addressed'),
      MailMode::Reroute => $this->t('Rerouted'),
      MailMode::Block => $policy->mail->isMisconfigured() ? $this->t('Blocked (reroute has no address)') : $this->t('Blocked'),
    };
    $http = match ($policy->http->mode) {
      HttpMode::Allow => $this->t('Every host allowed'),
      HttpMode::Denylist => $this->t('Listed hosts refused'),
      HttpMode::Allowlist => $this->t('Only listed hosts allowed'),
    };
    $payment = match ($policy->payment->mode) {
      PaymentMode::Allow => $this->t('Stored mode kept'),
      PaymentMode::Test => $policy->payment->disableLiveCredentials
        ? $this->t('Test mode; gateways with live credentials disabled')
        : $this->t('Test mode'),
      PaymentMode::Disable => $this->t('Disabled'),
    };
    $cron = $policy->cron;
    // An unacknowledged copy runs nothing outside core, whatever the policy
    // lists, so the table says that rather than what the policy alone does.
    $held = $cron->quarantineAfterClone && $this->marker->isUnacknowledged();
    // Whether the policy means to stop cron jobs on a site where it cannot.
    $unfiltered = !$this->cronGate->filtersCronJobs() && ($cron->exceptCore || $held || !$cron->disabledModules->isEmpty());
    // Reroute addresses matter only while mail is rerouted; stored ones left
    // over from an earlier setting are not shown as if they were in use.
    $rerouting = $policy->mail->effectiveMode() === MailMode::Reroute;
    $always = $rerouting
      ? array_values(array_diff($policy->mail->allowedRecipients->all(), $policy->mail->rerouteTo))
      : $policy->mail->allowedRecipients->all();

    $rows = [
      [
        $this->t('Mail'),
        $mail,
        $this->details([
          (string) $this->t('Reroute to') => $rerouting ? $policy->mail->rerouteTo : [],
          (string) $this->t('Always delivered to') => $always,
        ]),
      ],
      [
        $this->t('Outbound HTTP'),
        $http,
        $this->details([
          // Without the patterns that match nothing; the check names those.
          (string) $this->t('Allowed') => $policy->http->mode === HttpMode::Allowlist ? array_values(array_diff($policy->http->allowedHosts, $policy->http->allowed->unusable())) : [],
          (string) $this->t('Refused') => $policy->http->mode === HttpMode::Allow ? [] : array_values(array_diff($policy->http->deniedHosts, $policy->http->denied->unusable())),
        ]),
      ],
      [
        $this->t('Cron jobs'),
        match (TRUE) {
          // Nothing below can be acted on when cron jobs do not pass through
          // the gate (a replaced cron service, Ultimate Cron); the queues'
          // row still holds.
          $unfiltered => $this->t('All run: the cron runner on this site cannot be filtered'),
          $cron->exceptCore => $this->t('Modules outside core skipped'),
          $held => $this->t('Modules outside core held until the database move is acknowledged'),
          $cron->disabledModules->isEmpty() => $this->t('All run'),
          default => $this->t('Listed modules skipped'),
        },
        $this->details([(string) $this->t('Skipped') => $cron->exceptCore || $held || $unfiltered ? [] : $cron->disabledModules->all()]),
      ],
      [
        $this->t('Queues'),
        match (TRUE) {
          $cron->exceptCore => $this->t('Queues outside core suspended'),
          $held => $this->t('Queues outside core held until the database move is acknowledged'),
          $cron->disabledQueues->isEmpty() => $this->t('All run'),
          default => $this->t('Listed queues suspended'),
        },
        $this->details([(string) $this->t('Suspended') => $cron->exceptCore || $held ? [] : $cron->disabledQueues->all()]),
      ],
      [$this->t('Payment gateways'), $payment, $this->details([])],
      [
        $this->t('Webhooks'),
        $this->t('Listed routes answered with HTTP @code', ['@code' => $policy->webhooks->effectiveStatusCode()]),
        $this->details([(string) $this->t('Refused') => $policy->webhooks->refusedRoutes->all()]),
      ],
    ];
    $build['table'] = $this->scrollable([
      '#type' => 'table',
      '#header' => [$this->t('Area'), $this->t('Behavior'), $this->t('Details')],
      '#rows' => array_map(fn (array $row): array => [$this->rowHeader($row[0]), $row[1], $row[2]], $rows),
    ], $this->t('Policy in force'));
    return $build;
  }

  /**
   * A cell listing named groups of values.
   *
   * @param array<string, list<string>> $groups
   *   Values by group label; empty groups are left out.
   *
   * @return array<string, mixed>
   *   A table cell.
   */
  private function details(array $groups): array {
    $items = [];
    foreach ($groups as $label => $values) {
      if ($values) {
        $items[] = [
          '#markup' => $this->t('@label: @values', ['@label' => $label, '@values' => implode(', ', $values)]),
        ];
      }
    }
    if (!$items) {
      return ['data' => ['#markup' => $this->t('None')]];
    }
    return ['data' => ['#theme' => 'item_list', '#items' => $items]];
  }

  /**
   * Wraps a table so it scrolls sideways on narrow screens.
   *
   * The wrapper is a focusable, labelled region so keyboard users can scroll
   * it too.
   *
   * @param array<string, mixed> $table
   *   The table.
   * @param mixed $label
   *   The region's accessible name.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function scrollable(array $table, mixed $label): array {
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['environment-guard-scroll'],
        'role' => 'region',
        'tabindex' => '0',
        'aria-label' => $label,
      ],
      'table' => $table,
    ];
  }

  /**
   * A row header cell.
   *
   * @return array<string, mixed>
   *   A table cell.
   */
  private function rowHeader(mixed $label): array {
    return ['data' => $label, 'header' => TRUE, 'scope' => 'row'];
  }

  /**
   * A severity badge that names the severity in words.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function severityBadge(Severity $severity, mixed $text): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#attributes' => ['class' => ['environment-guard-severity', 'environment-guard-severity--' . $severity->value]],
      '#value' => $text,
    ];
  }

  /**
   * A link render array.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function link(mixed $text, string $route): array {
    return Link::fromTextAndUrl($text, Url::fromRoute($route))->toRenderable();
  }

  /**
   * The activity counters.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function activityTable(?Policy $policy, bool $can_administer): array {
    $labels = [
      ActivityRecorder::MAIL_REROUTED => $this->t('Email rerouted'),
      ActivityRecorder::MAIL_TRIMMED => $this->t('Email recipients removed'),
      ActivityRecorder::MAIL_BLOCKED => $this->t('Email blocked'),
      ActivityRecorder::HTTP_BLOCKED => $this->t('Outbound request blocked'),
      ActivityRecorder::CRON_SKIPPED => $this->t('Cron job skipped'),
      ActivityRecorder::QUEUE_SUSPENDED => $this->t('Queue suspended'),
      ActivityRecorder::WEBHOOK_REFUSED => $this->t('Webhook refused'),
    ];
    $rows = [];
    foreach ($this->activity->getActivity() as $category => $items) {
      foreach ($items as $item) {
        $rows[] = [
          $labels[$category] ?? $category,
          ['data' => ['#plain_text' => $item['item']]],
          $item['count'],
          $this->dateFormatter->format($item['last'], 'short'),
        ];
      }
    }
    $build = [
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('What was stopped')],
      'table' => $this->scrollable([
        '#type' => 'table',
        '#header' => [$this->t('Action'), $this->t('Item'), $this->t('Times'), $this->t('Latest')],
        '#rows' => $rows,
        '#empty' => $policy === NULL ? $this->t('Nothing is stopped on production.') : $this->t('Nothing has been stopped or changed yet.'),
      ], $this->t('What was stopped')),
    ];
    if ($rows && $can_administer) {
      $build['reset'] = $this->link($this->t('Reset the counters'), 'environment_guard.activity_reset');
    }
    return $build;
  }

  /**
   * What every detector saw.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function detectionDetails(Detection $detection): array {
    $answers = [];
    foreach ($detection->candidates as $candidate) {
      $answers[$candidate->source] = $candidate;
    }
    $rows = [];
    $sources = ['settings' => 'settings.php'];
    foreach ($this->environmentResolver->getDetectors() as $detector) {
      $sources[$detector->id()] = $detector->label();
    }
    foreach ($sources as $id => $label) {
      $answer = $answers[$id] ?? NULL;
      $rows[] = [
        ['data' => ['#plain_text' => $label]],
        $answer
          ? $this->t('@name (@type) from @variable', [
            '@name' => $answer->name,
            '@type' => $answer->type->label(),
            '@variable' => $answer->variable,
          ])
          : $this->t('Not present'),
      ];
    }
    return [
      '#type' => 'details',
      '#title' => $this->t('How the environment was identified'),
      'table' => $this->scrollable([
        '#type' => 'table',
        '#header' => [$this->t('Source, in order'), $this->t('Answer')],
        '#rows' => $rows,
      ], $this->t('How the environment was identified')),
      'fallback' => [
        '#markup' => '<p>' . $this->t('If nothing answers, the fallback is %fallback.', ['%fallback' => $detection->fallback]) . '</p>',
      ],
    ];
  }

}
