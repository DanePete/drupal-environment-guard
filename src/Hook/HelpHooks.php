<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Help hook implementations.
 */
final class HelpHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name === 'help.page.environment_guard') {
      $output = '<h2>' . $this->t('About') . '</h2>';
      $output .= '<p>' . $this->t('Environment Guard keeps copies of a production site, such as staging, development and local copies made from a production database, from emailing real people, calling production systems, running live cron jobs, taking real payments or answering webhooks they do not own. Which environment the site is on is read from settings.php and the hosting platform, never from the database, so a copied database cannot make a copy behave like production.') . '</p>';
      $output .= '<h2>' . $this->t('Uses') . '</h2>';
      $output .= '<dl>';
      $output .= '<dt>' . $this->t('Declaring the environment') . '</dt>';
      $output .= '<dd>' . $this->t('Pantheon, Acquia, Platform.sh and Upsun, Lagoon, Tugboat, DDEV and Lando are recognized automatically. Elsewhere (Docker, Kubernetes, a plain server), add <code>@code</code> (or staging, development, local) to settings.php, or set the ENVIRONMENT_GUARD_ENVIRONMENT environment variable. If nothing identifies the environment, the lockdown policy applies: everything is blocked until the environment is declared.', [
        '@code' => "\$settings['environment_guard']['environment'] = 'live';",
      ]) . '</dd>';
      $output .= '<dt>' . $this->t('Writing the policy') . '</dt>';
      $output .= '<dd>' . $this->t('On the <a href=":settings">settings page</a>, choose what staging, development and local copies do with mail, outbound HTTP, cron jobs and queues, payment gateways and webhooks. Production is never changed.', [':settings' => Url::fromRoute('environment_guard.settings')->toString()]) . '</dd>';
      $output .= '<dt>' . $this->t('Checking a copy') . '</dt>';
      $output .= '<dd>' . $this->t('After cloning a database, run <code>drush environment-guard:check</code>. It exits non-zero when something dangerous remains, such as a live API key outside production or work queued on production. Until the copy is acknowledged with <code>@acknowledge</code>, its cron jobs and queues outside core are held. The same findings are on the <a href=":report">report</a> and the status report.', [
        ':report' => Url::fromRoute('environment_guard.report')->toString(),
        '@acknowledge' => 'drush environment-guard:check --acknowledge',
      ]) . '</dd>';
      $output .= '</dl>';
      return $output;
    }
    return NULL;
  }

}
