<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Cron\CronGate;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Marker\CloneMarker;

/**
 * Reports a database that came from another environment.
 *
 * A copy of production stays a danger until someone acknowledges it, even
 * after cron has recorded the move: on most copies cron (automated_cron, the
 * platform's scheduled cron) runs before anyone runs the check.
 */
final class CloneCheck implements CheckInterface {

  use StringTranslationTrait;

  /**
   * Constructs a CloneCheck.
   *
   * @param \Drupal\environment_guard\Marker\CloneMarker $marker
   *   The clone marker.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Drupal\environment_guard\Cron\CronGate $cronGate
   *   The cron gate, to say whether work is held.
   */
  public function __construct(
    protected CloneMarker $marker,
    protected EnvironmentResolverInterface $environmentResolver,
    protected DateFormatterInterface $dateFormatter,
    protected CronGate $cronGate,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'clone';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Database origin');
  }

  /**
   * {@inheritdoc}
   */
  public function run(): array {
    $marker = $this->marker->getMarker();
    $environment = $this->environmentResolver->getEnvironment();
    // Say only what is held here. On a site whose cron jobs do not pass
    // through the gate (a replaced cron service, Ultimate Cron), the hold
    // reaches the queues and nothing else.
    $advice = match (TRUE) {
      !$this->cronGate->isQuarantined() => $this->t('Its caches, queued work and search index state came with it, and cron jobs and queues run as usual. Rebuild caches (<code>drush cache:rebuild</code>), check queued items before cron runs them, and reindex search if its backend is separate per environment.'),
      $this->cronGate->filtersCronJobs() => $this->t('Its caches, queued work and search index state came with it. Cron jobs and queues outside core are held until this is acknowledged. Rebuild caches (<code>drush cache:rebuild</code>), review or delete the queued items, and reindex search if its backend is separate per environment.'),
      default => $this->t('Its caches, queued work and search index state came with it. Queues outside core are held until this is acknowledged; cron jobs are not, because the cron runner on this site cannot be filtered, so every cron job runs. Rebuild caches (<code>drush cache:rebuild</code>), review or delete the queued items, and reindex search if its backend is separate per environment.'),
    };

    if ($marker !== NULL && $this->marker->isFromElsewhere()) {
      $type = EnvironmentType::tryFrom($marker['type']);
      return [
        new Finding('clone.from_elsewhere', $type === EnvironmentType::Production && !$environment->isProduction() ? Severity::Error : Severity::Warning,
          $this->t('This database was last used on %from (%type) and is now on %to', [
            '%from' => $marker['name'],
            '%type' => $type ? $type->label() : $marker['type'],
            '%to' => $environment->name,
          ]),
          $advice,
        ),
      ];
    }

    $move = $this->marker->getLastMove();
    if ($move !== NULL) {
      $type = EnvironmentType::tryFrom($move['from_type']);
      return [
        new Finding('clone.moved', $type === EnvironmentType::Production && !$environment->isProduction() ? Severity::Error : Severity::Warning,
          $this->t('This database came from %from (%type); noticed @when', [
            '%from' => $move['from_name'],
            '%type' => $type ? $type->label() : $move['from_type'],
            '@when' => $this->dateFormatter->format($move['detected'], 'short'),
          ]),
          $this->t('@advice Run <code>drush environment-guard:check --acknowledge</code> once that is done.', ['@advice' => $advice]),
        ),
      ];
    }

    if ($marker === NULL) {
      return [
        new Finding('clone.unrecorded', Severity::Info,
          $this->t('The environment has not been recorded in the database yet'),
          $this->t('It is recorded by cron and by <code>drush environment-guard:check</code>.'),
        ),
      ];
    }
    return [
      new Finding('clone.same', Severity::Ok,
        $this->t('The database has only been used on this environment since @when', ['@when' => $this->dateFormatter->format($marker['recorded'], 'short')]),
      ),
    ];
  }

}
