<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Form;

use Drupal\Component\Utility\EmailValidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\Url;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Policy\HostMatcher;
use Drupal\environment_guard\Policy\PolicyResolver;
use Drupal\environment_guard\Policy\WebhookPolicy;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Edits the policy for each kind of non-production environment.
 *
 * Services are protected, not private or readonly: forms are serialized
 * into the form cache, and readonly properties cannot be restored.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * Module and queue name patterns.
   */
  private const NAME_PATTERN = '/^[A-Za-z0-9_.:*-]+$/';

  /**
   * Email allowlist patterns.
   */
  private const RECIPIENT_PATTERN = '/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]*@[A-Za-z0-9.*-]+$/';

  /**
   * Constructs a SettingsForm.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typedConfigManager
   *   The typed config manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler, to list cron implementations.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module list, for module names.
   * @param \Drupal\Core\Queue\QueueWorkerManagerInterface $queueWorkerManager
   *   The queue worker manager, to list queues.
   * @param \Drupal\Core\Routing\RouteProviderInterface $routeProvider
   *   The route provider, to warn about unknown routes.
   * @param \Drupal\Component\Utility\EmailValidatorInterface $emailValidator
   *   The email validator.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected ModuleExtensionList $moduleList,
    protected QueueWorkerManagerInterface $queueWorkerManager,
    protected RouteProviderInterface $routeProvider,
    protected EmailValidatorInterface $emailValidator,
    protected EnvironmentResolverInterface $environmentResolver,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'environment_guard_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   The configuration names.
   */
  protected function getEditableConfigNames(): array {
    return ['environment_guard.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'environment_guard/admin';
    $form['#cache']['contexts'][] = 'environment_guard_environment';
    $detection = $this->environmentResolver->getDetection();
    $environment = $detection->environment;

    $form['current'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['environment-guard-summary']],
      'text' => [
        '#markup' => '<p>' . ($detection->isLockdown()
          ? $this->t('This environment could not be identified, so the built-in lockdown policy is in force here and these settings do not apply to it. <a href=":report">See how to declare it</a>.', [':report' => Url::fromRoute('environment_guard.report')->toString()])
          : $this->t('This site is the @type environment %name. <a href=":report">View the report</a>.', [
            '@type' => $environment->type->label(),
            '%name' => $environment->name,
            ':report' => Url::fromRoute('environment_guard.report')->toString(),
          ])) . '</p>',
      ],
      'production' => [
        '#markup' => '<p>' . $this->t('These policies apply to copies of the site. Production is never changed, and an environment nobody declared gets the lockdown policy, which only settings.php can change.') . '</p>',
      ],
    ];

    $config = $this->config('environment_guard.settings');
    $cron_modules = $this->cronModules();
    $queues = $this->queueWorkers();

    $form['tabs'] = [
      '#type' => 'vertical_tabs',
      '#title' => $this->t('Policies'),
      '#default_tab' => $environment->type === EnvironmentType::Unknown || $environment->isProduction() ? 'edit-policies-staging' : 'edit-policies-' . $environment->type->value,
    ];
    $form['policies'] = ['#tree' => TRUE];
    foreach (EnvironmentType::guarded() as $type) {
      $row = $config->get('policies.' . $type->value);
      $row = is_array($row) ? array_replace_recursive(PolicyResolver::DEFAULT_POLICY, $row) : PolicyResolver::DEFAULT_POLICY;
      $form['policies'][$type->value] = $this->policyElement($type, $row, $cron_modules, $queues);
    }
    return parent::buildForm($form, $form_state);
  }

  /**
   * Builds the fields for one environment type.
   *
   * @param \Drupal\environment_guard\Environment\EnvironmentType $type
   *   The type.
   * @param array<string, array<string, mixed>> $row
   *   The stored policy.
   * @param array<string, string> $cron_modules
   *   Modules implementing hook_cron(), name to label.
   * @param array<string, string> $queues
   *   Queue workers, ID to label.
   *
   * @return array<string, mixed>
   *   The element.
   */
  private function policyElement(EnvironmentType $type, array $row, array $cron_modules, array $queues): array {
    $key = $type->value;
    $name = static fn (string $path): string => 'policies[' . $key . '][' . str_replace('.', '][', $path) . ']';
    $is = static fn (string $path, string $value): array => [':input[name="' . $name($path) . '"]' => ['value' => $value]];

    $element = [
      '#type' => 'details',
      '#title' => $type->label(),
      '#group' => 'tabs',
      '#description' => match ($type) {
        EnvironmentType::Staging => $this->t('Pre-production copies such as Pantheon test, Acquia test or a Platform.sh staging environment.'),
        EnvironmentType::Development => $this->t('Development copies such as Pantheon dev and Multidevs, Acquia dev, branch and preview environments.'),
        default => $this->t('Copies on a developer machine, such as DDEV or Lando.'),
      },
    ];

    $element['mail'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Mail'),
    ];
    $element['mail']['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Mail to anyone not on the allowed list'),
      '#options' => [
        'reroute' => $this->t('Reroute to the addresses below'),
        'block' => $this->t('Block'),
        'allow' => $this->t('Send as addressed'),
      ],
      'reroute' => ['#description' => $this->t('The original recipients are kept in X-Environment-Guard-Original-To, -Cc and -Bcc headers.')],
      'block' => ['#description' => $this->t('Nothing is sent. Messages are logged without addresses.')],
      'allow' => ['#description' => $this->t('Real recipients receive mail from this copy.')],
      '#default_value' => $row['mail']['mode'],
    ];
    $element['mail']['reroute_to'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Reroute to'),
      '#description' => $this->t('One address per line.'),
      '#rows' => 3,
      '#default_value' => implode("\n", $row['mail']['reroute_to']),
      '#states' => [
        'visible' => $is('mail.mode', 'reroute'),
        'required' => $is('mail.mode', 'reroute'),
      ],
    ];
    $element['mail']['subject_prefix'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Subject prefix for rerouted mail'),
      '#description' => $this->t('For example "[@type] ". Leave empty for none.', ['@type' => $type->value]),
      '#maxlength' => 64,
      '#size' => 30,
      '#default_value' => $row['mail']['subject_prefix'],
      '#states' => ['visible' => $is('mail.mode', 'reroute')],
    ];
    $element['mail']['allowed_recipients'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Always deliver to'),
      '#description' => $this->t('Addresses that receive mail as addressed, one per line. Use * as a wildcard, for example *@example.com.'),
      '#rows' => 3,
      '#default_value' => implode("\n", $row['mail']['allowed_recipients']),
      '#states' => ['invisible' => $is('mail.mode', 'allow')],
    ];

    $element['http'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Outbound HTTP'),
      '#description' => $this->t("Applies to requests through Drupal's HTTP client. Patterns: api.example.com, *.example.com (subdomains), .example.com (domain and subdomains), 192.0.2.10, 10.0.0.0/8, or * for every host."),
    ];
    $element['http']['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Outbound requests'),
      '#options' => [
        'denylist' => $this->t('Refuse the listed hosts'),
        'allowlist' => $this->t('Allow only the listed hosts'),
        'allow' => $this->t('Allow every host'),
      ],
      '#default_value' => $row['http']['mode'],
    ];
    $element['http']['denied_hosts'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Refused hosts'),
      '#description' => $this->t('Hosts only production may call, such as payment, ERP and CRM endpoints. One per line. Refused in both modes.'),
      '#rows' => 4,
      '#default_value' => implode("\n", $row['http']['denied_hosts']),
      '#states' => ['invisible' => $is('http.mode', 'allow')],
    ];
    $element['http']['allowed_hosts'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Allowed hosts'),
      '#description' => $this->t('The only hosts this environment may call. One per line.'),
      '#rows' => 4,
      '#default_value' => implode("\n", $row['http']['allowed_hosts']),
      '#states' => ['visible' => $is('http.mode', 'allowlist')],
    ];

    [$checked_modules, $other_modules] = $this->splitKnown($row['cron']['disabled_modules'], $cron_modules);
    [$checked_queues, $other_queues] = $this->splitKnown($row['cron']['disabled_queues'], $queues);
    $element['cron'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Cron jobs and queues'),
    ];
    $element['cron']['disabled_modules'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Skip the cron jobs of'),
      '#options' => $cron_modules,
      '#default_value' => $checked_modules,
      '#description' => $cron_modules ? '' : $this->t('No installed module implements hook_cron().'),
    ];
    $element['cron']['disabled_modules_other'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Other modules to skip'),
      '#description' => $this->t('Module machine names, one per line, for modules not installed yet. Use * as a wildcard.'),
      '#rows' => 2,
      '#default_value' => implode("\n", $other_modules),
    ];
    $element['cron']['disabled_queues'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Suspend the queues'),
      '#options' => $queues,
      '#default_value' => $checked_queues,
      '#description' => $this->t('Items stay queued and are processed once the queue is no longer suspended. Applies to cron, drush queue:run and other runners.'),
    ];
    $element['cron']['disabled_queues_other'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Other queues to suspend'),
      '#description' => $this->t('Queue IDs, one per line. Use * as a wildcard.'),
      '#rows' => 2,
      '#default_value' => implode("\n", $other_queues),
    ];
    $element['cron']['quarantine_after_clone'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Hold everything outside core after a database copy'),
      '#default_value' => ($row['cron']['quarantine_after_clone'] ?? TRUE) !== FALSE,
      '#description' => $this->t('When the database arrives from another environment, cron jobs and queues outside core wait until someone runs <code>@command</code> or acknowledges it on the report. Work queued on the source, such as order exports or queued mail, is not processed by the first cron run on the copy.', [
        '@command' => 'drush environment-guard:check --acknowledge',
      ]),
    ];

    $element['payment'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Commerce payment gateways'),
      '#description' => $this->moduleHandler->moduleExists('commerce_payment') ? '' : $this->t('Takes effect once Commerce Payment is installed.'),
    ];
    $element['payment']['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Payment gateways'),
      '#options' => [
        'test' => $this->t('Force test mode'),
        'disable' => $this->t('Disable'),
        'allow' => $this->t('Keep the stored mode'),
      ],
      'test' => ['#description' => $this->t('A gateway without a test mode is disabled instead. Nothing is written to the database.')],
      '#default_value' => $row['payment']['mode'],
    ];
    $element['payment']['disable_live_credentials'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Disable gateways whose stored credentials look live'),
      '#description' => $this->t('Some gateways charge real cards with a live key even in test mode, for example any key starting sk_live_.'),
      '#default_value' => $row['payment']['disable_live_credentials'],
      '#states' => ['visible' => $is('payment.mode', 'test')],
    ];

    $element['webhooks'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Webhooks'),
    ];
    $element['webhooks']['refused_routes'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Refused routes'),
      '#description' => $this->t('Route names this environment does not own, one per line, such as commerce_payment.notify. Use * as a wildcard.'),
      '#rows' => 3,
      '#default_value' => implode("\n", $row['webhooks']['refused_routes']),
    ];
    $element['webhooks']['status_code'] = [
      '#type' => 'select',
      '#title' => $this->t('Answer refused requests with'),
      '#options' => [
        403 => $this->t('403 Forbidden (the sender retries, then may disable the endpoint)'),
        404 => $this->t('404 Not Found'),
        410 => $this->t('410 Gone'),
        503 => $this->t('503 Service Unavailable'),
        200 => $this->t('200 OK (acknowledge and drop)'),
        202 => $this->t('202 Accepted (acknowledge and drop)'),
        204 => $this->t('204 No Content (acknowledge and drop)'),
      ],
      '#default_value' => (int) $row['webhooks']['status_code'],
    ];
    return $element;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    foreach (EnvironmentType::guarded() as $type) {
      $key = $type->value;
      $values = $form_state->getValue(['policies', $key]);
      if (!is_array($values)) {
        continue;
      }
      $element = 'policies][' . $key . '][';
      $label = $type->label();

      $reroute = self::lines($values['mail']['reroute_to'] ?? '', TRUE);
      foreach ($reroute as $address) {
        if (!$this->emailValidator->isValid($address)) {
          $args = ['@type' => $label, '%address' => $address];
          $form_state->setErrorByName($element . 'mail][reroute_to', $this->t('@type: %address is not a valid email address.', $args));
        }
      }
      if (($values['mail']['mode'] ?? '') === 'reroute' && !$reroute) {
        $form_state->setErrorByName($element . 'mail][reroute_to', $this->t('@type: enter at least one address to reroute to, or choose to block mail.', ['@type' => $label]));
      }
      foreach (self::lines($values['mail']['allowed_recipients'] ?? '', TRUE) as $pattern) {
        if (preg_match(self::RECIPIENT_PATTERN, $pattern) !== 1) {
          $args = ['@type' => $label, '%pattern' => $pattern];
          $form_state->setErrorByName($element . 'mail][allowed_recipients', $this->t('@type: %pattern is not an address or an address pattern such as *@example.com.', $args));
        }
      }
      if (preg_match('/[\r\n]/', (string) ($values['mail']['subject_prefix'] ?? '')) === 1) {
        $form_state->setErrorByName($element . 'mail][subject_prefix', $this->t('@type: the subject prefix cannot contain line breaks.', ['@type' => $label]));
      }

      foreach (['allowed_hosts', 'denied_hosts'] as $field) {
        foreach (self::lines($values['http'][$field] ?? '') as $pattern) {
          if (!HostMatcher::isValidPattern($pattern)) {
            $args = ['@type' => $label, '%pattern' => $pattern];
            $form_state->setErrorByName($element . 'http][' . $field, $this->t('@type: %pattern is not a host pattern.', $args));
          }
        }
      }
      foreach (['disabled_modules_other', 'disabled_queues_other'] as $field) {
        foreach (self::lines($values['cron'][$field] ?? '') as $pattern) {
          if (preg_match(self::NAME_PATTERN, $pattern) !== 1) {
            $args = ['@type' => $label, '%pattern' => $pattern];
            $form_state->setErrorByName($element . 'cron][' . $field, $this->t('@type: %pattern is not a valid name.', $args));
          }
        }
      }
      foreach (self::lines($values['webhooks']['refused_routes'] ?? '') as $pattern) {
        if (preg_match(self::NAME_PATTERN, $pattern) !== 1) {
          $args = ['@type' => $label, '%pattern' => $pattern];
          $form_state->setErrorByName($element . 'webhooks][refused_routes', $this->t('@type: %pattern is not a valid route name.', $args));
        }
      }
      if (!in_array((int) ($values['webhooks']['status_code'] ?? 0), WebhookPolicy::STATUS_CODES, TRUE)) {
        $form_state->setErrorByName($element . 'webhooks][status_code', $this->t('@type: choose a response code from the list.', ['@type' => $label]));
      }
    }
    if ($form_state->hasAnyErrors()) {
      return;
    }

    // The schema's constraints are the source of truth; check the result
    // against them too, so the form can never save what validation rejects.
    $data = $this->config('environment_guard.settings')->getRawData();
    $data['policies'] = $this->policiesFromValues($form_state);
    $violations = $this->typedConfigManager->createFromNameAndData('environment_guard.settings', $data)->validate();
    foreach ($violations as $violation) {
      $path = (string) preg_replace(['/^policies\./', '/\.\d+$/'], '', $violation->getPropertyPath());
      $form_state->setErrorByName('policies][' . str_replace('.', '][', $path), $violation->getMessage());
    }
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
    $policies = $this->policiesFromValues($form_state);
    $this->config('environment_guard.settings')->set('policies', $policies)->save();

    // Unknown route names are allowed (a module may come later) but worth a
    // second look.
    $unknown = [];
    foreach ($policies as $row) {
      foreach ($row['webhooks']['refused_routes'] as $route) {
        if (!str_contains($route, '*') && !$this->routeExists($route)) {
          $unknown[$route] = $route;
        }
      }
    }
    if ($unknown) {
      $this->messenger()->addWarning($this->t('No route is currently named %routes. It is refused once a module provides it.', ['%routes' => implode(', ', $unknown)]));
    }
    parent::submitForm($form, $form_state);
  }

  /**
   * Turns submitted values into the configuration structure.
   *
   * @return array<string, array<string, array<string, mixed>>>
   *   The "policies" mapping.
   */
  private function policiesFromValues(FormStateInterface $form_state): array {
    $policies = [];
    foreach (EnvironmentType::guarded() as $type) {
      $values = $form_state->getValue(['policies', $type->value]);
      $values = is_array($values) ? $values : [];
      $checked = static fn (mixed $checkboxes): array => is_array($checkboxes) ? array_values(array_map('strval', array_filter($checkboxes))) : [];
      $policies[$type->value] = [
        'mail' => [
          'mode' => (string) ($values['mail']['mode'] ?? 'block'),
          'reroute_to' => self::lines($values['mail']['reroute_to'] ?? '', TRUE),
          'allowed_recipients' => self::lines($values['mail']['allowed_recipients'] ?? '', TRUE),
          'subject_prefix' => (string) ($values['mail']['subject_prefix'] ?? ''),
        ],
        'http' => [
          'mode' => (string) ($values['http']['mode'] ?? 'denylist'),
          'allowed_hosts' => self::lines($values['http']['allowed_hosts'] ?? ''),
          'denied_hosts' => self::lines($values['http']['denied_hosts'] ?? ''),
        ],
        'cron' => [
          'disabled_modules' => array_values(array_unique(array_merge($checked($values['cron']['disabled_modules'] ?? []), self::lines($values['cron']['disabled_modules_other'] ?? '')))),
          'disabled_queues' => array_values(array_unique(array_merge($checked($values['cron']['disabled_queues'] ?? []), self::lines($values['cron']['disabled_queues_other'] ?? '')))),
          'quarantine_after_clone' => (bool) ($values['cron']['quarantine_after_clone'] ?? TRUE),
        ],
        'payment' => [
          'mode' => (string) ($values['payment']['mode'] ?? 'test'),
          'disable_live_credentials' => (bool) ($values['payment']['disable_live_credentials'] ?? TRUE),
        ],
        'webhooks' => [
          'refused_routes' => self::lines($values['webhooks']['refused_routes'] ?? ''),
          'status_code' => (int) ($values['webhooks']['status_code'] ?? 403),
        ],
      ];
    }
    return $policies;
  }

  /**
   * Modules implementing hook_cron(), keyed by machine name.
   *
   * @return array<string, string>
   *   Labels.
   */
  private function cronModules(): array {
    $modules = [];
    $this->moduleHandler->invokeAllWith('cron', function (callable $hook, string $module) use (&$modules): void {
      // Only collect; the hook itself is not called.
      if ($module !== 'environment_guard' && $this->moduleList->exists($module)) {
        $args = ['@name' => $this->moduleList->getName($module), '@machine' => $module];
        $modules[$module] = $this->t('@name (@machine)', $args)->render();
      }
    });
    asort($modules, SORT_NATURAL | SORT_FLAG_CASE);
    return $modules;
  }

  /**
   * Queue workers, keyed by plugin ID.
   *
   * @return array<string, string>
   *   Labels.
   */
  private function queueWorkers(): array {
    $queues = [];
    foreach ($this->queueWorkerManager->getDefinitions() as $id => $definition) {
      $title = is_array($definition) ? ($definition['title'] ?? $id) : $id;
      $queues[(string) $id] = $this->t('@title (@id)', ['@title' => (string) $title, '@id' => $id])->render();
    }
    asort($queues, SORT_NATURAL | SORT_FLAG_CASE);
    return $queues;
  }

  /**
   * Splits stored names into ones offered as checkboxes and the rest.
   *
   * @param list<string> $stored
   *   Stored names and patterns.
   * @param array<string, string> $options
   *   The checkbox options.
   *
   * @return array{list<string>, list<string>}
   *   Checked option keys, and the remaining entries.
   */
  private function splitKnown(array $stored, array $options): array {
    $checked = [];
    $other = [];
    foreach ($stored as $name) {
      if (isset($options[$name])) {
        $checked[] = $name;
      }
      else {
        $other[] = $name;
      }
    }
    return [$checked, $other];
  }

  /**
   * Whether a route exists.
   */
  private function routeExists(string $name): bool {
    try {
      $this->routeProvider->getRouteByName($name);
      return TRUE;
    }
    catch (RouteNotFoundException) {
      return FALSE;
    }
  }

  /**
   * Splits a textarea into trimmed, unique, non-empty lines.
   *
   * @param mixed $text
   *   The submitted text.
   * @param bool $commas
   *   Whether commas also separate entries (address lists).
   *
   * @return list<string>
   *   The entries.
   */
  private static function lines(mixed $text, bool $commas = FALSE): array {
    if (!is_string($text)) {
      return [];
    }
    $parts = preg_split($commas ? '/[\r\n,]+/' : '/[\r\n]+/', $text) ?: [];
    return array_values(array_unique(array_filter(array_map('trim', $parts), static fn (string $line): bool => $line !== '')));
  }

}
