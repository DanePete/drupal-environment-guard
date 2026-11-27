<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandResult;
use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Check\CheckRunner;
use Drupal\environment_guard\Check\ConfigCredentialsCheck;
use Drupal\environment_guard\Check\Finding;
use Drupal\environment_guard\Check\Severity;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Marker\CloneMarker;
use Drupal\environment_guard\Policy\PolicyResolverInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Drush commands for deploy pipelines and post-clone scripts.
 */
final class EnvironmentGuardCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs an EnvironmentGuardCommands object.
   *
   * @param \Drupal\environment_guard\Check\CheckRunner $checkRunner
   *   The check runner.
   * @param \Drupal\environment_guard\Check\ConfigCredentialsCheck $credentialsCheck
   *   The credentials check, so the command can ask for a fresh scan.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\environment_guard\Marker\CloneMarker $marker
   *   The clone marker.
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   */
  public function __construct(
    protected CheckRunner $checkRunner,
    #[Autowire(service: 'environment_guard.check.credentials')]
    protected ConfigCredentialsCheck $credentialsCheck,
    protected EnvironmentResolverInterface $environmentResolver,
    protected PolicyResolverInterface $policies,
    protected CloneMarker $marker,
    protected ActivityRecorder $activity,
  ) {
    parent::__construct();
  }

  /**
   * Checks this environment for danger, for example after a database clone.
   *
   * Exits 1 when any finding is a danger (or, with --fail-on-warning, a
   * warning), so a deploy or post-clone script can stop. Records the
   * environment in the database first, so a database copied from
   * production is reported as a danger until it is acknowledged, whether
   * or not cron ran before the check. With --acknowledge the move is
   * cleared first, so the exit code says whether anything else is wrong;
   * cron jobs and queues held after the copy resume. The option is not
   * called --strict because Drush already has a global option of that name.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'environment-guard:check', aliases: ['eg-check'])]
  #[CLI\Option(name: 'fail-on-warning', description: 'Also exit 1 on warnings.')]
  #[CLI\Option(name: 'acknowledge', description: 'Mark a reported database move as dealt with.')]
  #[CLI\FieldLabels(labels: [
    'severity' => 'Severity',
    'check' => 'Area',
    'title' => 'Finding',
    'description' => 'Details',
    'id' => 'ID',
  ])]
  #[CLI\DefaultTableFields(fields: ['severity', 'check', 'title'])]
  #[CLI\Usage(name: 'drush environment-guard:check', description: 'Report findings; exit 1 on danger.')]
  #[CLI\Usage(name: 'drush environment-guard:check --fail-on-warning --format=json', description: 'For a pipeline: JSON output, exit 1 on danger or warning.')]
  #[CLI\Usage(name: 'drush environment-guard:check --acknowledge', description: 'After dealing with a cloned database, clear the notice.')]
  public function check(array $options = ['fail-on-warning' => FALSE, 'acknowledge' => FALSE, 'format' => 'table']): CommandResult {
    $this->credentialsCheck->setFresh(TRUE);
    $this->marker->update();
    $acknowledged = NULL;
    if (!empty($options['acknowledge'])) {
      $acknowledged = $this->marker->getLastMove();
      $this->marker->acknowledge();
    }
    $findings = $this->checkRunner->run();
    if ($acknowledged !== NULL) {
      array_unshift($findings, new Finding('clone.acknowledged', Severity::Info,
        new TranslatableMarkup('Acknowledged that this database came from %from; held cron jobs and queues resume', ['%from' => $acknowledged['from_name']]),
        NULL,
        'clone',
      ));
    }

    $rows = array_map(static fn (Finding $finding): array => $finding->toArray(), $findings);
    $worst = CheckRunner::worst($findings);
    $fail = $worst === Severity::Error || (!empty($options['fail-on-warning']) && $worst === Severity::Warning);
    return CommandResult::dataWithExitCode(new RowsOfFields($rows), $fail ? self::EXIT_FAILURE : self::EXIT_SUCCESS);
  }

  /**
   * Shows the detected environment and the policy in force.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'environment-guard:status', aliases: ['eg-status'])]
  #[CLI\FieldLabels(labels: [
    'environment' => 'Environment',
    'type' => 'Type',
    'source' => 'Identified by',
    'variable' => 'Variable',
    'policy' => 'Policy',
  ])]
  #[CLI\Usage(name: 'drush environment-guard:status --format=json', description: 'The environment and policy as JSON.')]
  public function status(array $options = ['format' => 'table']): PropertyList {
    $detection = $this->environmentResolver->getDetection();
    $environment = $detection->environment;
    $summary = '';
    foreach ($this->checkRunner->getChecks() as $check) {
      if ($check->id() === 'policy') {
        foreach ($check->run() as $finding) {
          if (in_array($finding->id, ['policy.summary', 'policy.production'], TRUE)) {
            $summary = PlainTextOutput::renderFromHtml((string) $finding->title);
          }
        }
      }
    }
    return new PropertyList([
      'environment' => $environment->name,
      'type' => $environment->type->value,
      'source' => $environment->source,
      'variable' => $environment->variable,
      'policy' => $summary,
    ]);
  }

  /**
   * Lists what was blocked, rerouted, skipped or refused.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'environment-guard:activity', aliases: ['eg-activity'])]
  #[CLI\Option(name: 'reset', description: 'Clear the counters after listing them.')]
  #[CLI\FieldLabels(labels: [
    'category' => 'Action',
    'item' => 'Item',
    'count' => 'Times',
    'last' => 'Latest',
  ])]
  #[CLI\Usage(name: 'drush environment-guard:activity', description: 'What the guard stopped on this environment.')]
  public function activity(array $options = ['reset' => FALSE, 'format' => 'table']): RowsOfFields {
    $rows = [];
    foreach ($this->activity->getActivity() as $category => $items) {
      foreach ($items as $item) {
        $rows[] = [
          'category' => $category,
          'item' => $item['item'],
          'count' => $item['count'],
          'last' => date('c', $item['last']),
        ];
      }
    }
    if (!empty($options['reset'])) {
      $this->activity->reset();
    }
    return new RowsOfFields($rows);
  }

}
