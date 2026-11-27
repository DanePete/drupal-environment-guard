<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Payment;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryOverrideInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\StorableConfigBase;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\environment_guard\Config\CredentialScanner;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Policy\PaymentMode;
use Drupal\environment_guard\Policy\Policy;

/**
 * Keeps Commerce payment gateways away from live providers outside production.
 *
 * A configuration override changes what is loaded, never what is stored:
 * nothing is written to the database, and the gateway's edit form (which
 * loads configuration without overrides) still shows the stored values.
 *
 * Per gateway, judged on its effective configuration (the stored values,
 * Key module overrides and settings.php $config lines together):
 * - a gateway the guard disables also loses every credential: each string
 *   in its plugin configuration that does not choose behavior is blanked,
 *   and its mode is set to the plugin's test mode. Commerce consults
 *   "status" only when it lists gateways for checkout; refunds, voids,
 *   captures, saved-card deletion and recurring charges call the plugin of
 *   whichever gateway the payment references, so "disabled" alone would
 *   still reach the provider;
 * - a gateway is disabled in "disable" mode and lockdown, when it holds a
 *   live-format credential (some gateways choose live or test from the key
 *   and ignore the mode), when its plugin has no "test" mode (forcing an
 *   unknown value could fall through to live), and when it is already
 *   disabled;
 * - otherwise it runs in test mode;
 * - manual gateways (cash, invoice, bank transfer) contact no provider and
 *   are left alone, except that "disable" mode turns them off.
 *
 * settings.php $config lines win over every module override, so the values
 * this override sets are also removed from $GLOBALS['config'] for that
 * gateway. The lines are remembered as they were, so the post-clone check
 * can report them.
 *
 * Registered only when commerce_payment is installed, and with service
 * closures, so loading any configuration does not build the policy or the
 * plugin manager until a gateway is actually loaded.
 */
final class PaymentGatewayOverrides implements ConfigFactoryOverrideInterface {

  /**
   * The configuration prefix of payment gateways.
   */
  public const PREFIX = 'commerce_payment.commerce_payment_gateway.';

  /**
   * Plugin configuration keys that choose behavior and hold no secret.
   */
  public const STRUCTURAL_KEYS = ['mode', 'display_label', 'payment_method_types', 'collect_billing_information'];

  /**
   * Mode names that select a provider's test system, in order of preference.
   */
  public const TEST_MODES = ['test', 'sandbox', 'testing', 'development', 'staging', 'demo'];

  /**
   * The gateway is not changed.
   */
  public const KEEP = 'keep';

  /**
   * The gateway runs in test mode.
   */
  public const TEST = 'test';

  /**
   * A manual gateway is switched off ("disable" mode).
   */
  public const OFF = 'off';

  /**
   * The gateway is disabled and its credentials are blanked.
   */
  public const DISABLE = 'disable';

  /**
   * Commerce's interface for gateways with no remote provider.
   *
   * Named as a string so this class loads without Commerce.
   */
  private const MANUAL_INTERFACE = 'Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\ManualPaymentGatewayInterface';

  /**
   * Gateways whose edit form submitted them, so their values are deliberate.
   *
   * @var \WeakMap<object, true>|null
   */
  private static ?\WeakMap $submitted = NULL;

  /**
   * Plugin IDs whose definitions are being looked up, to stop re-entry.
   *
   * @var array<string, true>
   */
  private array $resolving = [];

  /**
   * The settings.php $config entries for gateways, as settings.php set them.
   *
   * @var array<string, array<mixed>>
   */
  private array $settingsEntries = [];

  /**
   * The settings.php entries for gateways as the override left them.
   *
   * @var array<string, mixed>
   */
  private array $neutralized = [];

  /**
   * Key module values by key ID; NULL when no such key exists.
   *
   * @var array<string, string|null>
   */
  private array $keyValues = [];

  /**
   * Returns the Key module's repository, when Key is installed.
   *
   * @var (\Closure(): object)|null
   */
  private ?\Closure $keyRepository = NULL;

  /**
   * Returns the Key module's configuration override, when Key is installed.
   *
   * @var (\Closure(): \Drupal\Core\Config\ConfigFactoryOverrideInterface)|null
   */
  private ?\Closure $keyOverrides = NULL;

  /**
   * Constructs a PaymentGatewayOverrides object.
   *
   * @param \Closure(): \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   Returns the policy resolver.
   * @param \Closure(): \Drupal\Component\Plugin\PluginManagerInterface $gatewayManager
   *   Returns the payment gateway plugin manager.
   * @param \Drupal\Core\Config\StorageInterface $storage
   *   The active configuration storage.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver. It reads no configuration, so it is safe to
   *   use while the config factory computes cache keys.
   * @param \Closure(): \Psr\Log\LoggerInterface $logger
   *   Returns the environment_guard logger channel. A closure, because a
   *   logger (syslog) can need the config factory, which is being built
   *   when this override is.
   */
  public function __construct(
    protected \Closure $policies,
    protected \Closure $gatewayManager,
    protected StorageInterface $storage,
    protected EnvironmentResolverInterface $environmentResolver,
    protected \Closure $logger,
  ) {}

  /**
   * Lets the override see credentials the Key module supplies.
   *
   * @param \Closure(): object $repository
   *   Returns the key.repository service.
   * @param \Closure(): \Drupal\Core\Config\ConfigFactoryOverrideInterface $overrides
   *   Returns the key.config_override service.
   */
  public function setKeyServices(\Closure $repository, \Closure $overrides): void {
    $this->keyRepository = $repository;
    $this->keyOverrides = $overrides;
  }

  /**
   * Forgets what was remembered during this request.
   *
   * For tests that change settings.php values and Key values within one
   * process; in a real request they never change. A settings.php entry the
   * override neutralized is put back as settings.php wrote it, unless
   * something has replaced it since.
   */
  public function reset(): void {
    foreach ($this->settingsEntries as $name => $original) {
      if (array_key_exists($name, $this->neutralized) && ($GLOBALS['config'][$name] ?? NULL) === $this->neutralized[$name]) {
        $GLOBALS['config'][$name] = $original;
      }
    }
    $this->settingsEntries = [];
    $this->neutralized = [];
    $this->keyValues = [];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string> $names
   *   Configuration names being loaded.
   *
   * @return array<string, array<string, mixed>>
   *   Overrides keyed by configuration name.
   */
  public function loadOverrides($names): array {
    $gateways = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, self::PREFIX)));
    if (!$gateways) {
      return [];
    }
    $policy = ($this->policies)()->getActivePolicy();
    if ($policy === NULL || $policy->payment->mode === PaymentMode::Allow) {
      return [];
    }

    $overrides = [];
    foreach ($this->storage->readMultiple($gateways) as $name => $data) {
      if (!is_array($data)) {
        continue;
      }
      $override = $this->evaluate($name, $data, $policy)['override'];
      if ($override) {
        $overrides[$name] = $override;
        $this->neutralizeSettings($name, $override);
      }
    }
    return $overrides;
  }

  /**
   * Describes what the guard does with one gateway on this environment.
   *
   * @param string $id
   *   The gateway ID.
   *
   * @return array{stored: array<mixed>, settings: array<mixed>|null, configuration: array<mixed>, status: bool, live: list<array{path: string, label: string, prefix: string, source: string}>, handling: string, override: array<string, mixed>}|null
   *   NULL when the gateway is not stored or no policy changes gateways.
   *   Otherwise: the stored values; the settings.php entry as written; the
   *   effective configuration and status before the guard; live-format
   *   credentials found and where they came from ("stored", "key" or
   *   "settings.php"), never the values; one of the handling constants; and
   *   the override applied.
   */
  public function inspect(string $id): ?array {
    $policy = ($this->policies)()->getActivePolicy();
    if ($policy === NULL || $policy->payment->mode === PaymentMode::Allow) {
      return NULL;
    }
    $stored = $this->storage->read(self::PREFIX . $id);
    return is_array($stored) ? $this->evaluate(self::PREFIX . $id, $stored, $policy) : NULL;
  }

  /**
   * Puts back the stored values of anything the override changed.
   *
   * Called before a gateway is saved outside production. A gateway loaded
   * with the override and saved again (a gateway module's onboarding, a
   * recipe, a config action, custom code) would otherwise store "disabled",
   * test mode and blank credentials, which a configuration export would
   * then carry to production. Values a person saved through the gateway's
   * edit form, which loads the stored values, are kept as submitted.
   *
   * @return list<string>
   *   The dotted paths that were restored.
   */
  public function restoreStoredValues(ConfigEntityInterface $gateway): array {
    if ($gateway->isNew() || $gateway->isSyncing() || isset(self::$submitted[$gateway])) {
      return [];
    }
    $policy = ($this->policies)()->getActivePolicy();
    if ($policy === NULL || $policy->payment->mode === PaymentMode::Allow) {
      return [];
    }
    $name = self::PREFIX . ($gateway->getOriginalId() ?? $gateway->id());
    $stored = $this->storage->read($name);
    if (!is_array($stored)) {
      return [];
    }
    $override = $this->evaluate($name, $stored, $policy)['override'];
    $values = ['status' => $gateway->status(), 'configuration' => $gateway->get('configuration')];
    $restored = [];
    foreach (self::leafPaths($override) as $path) {
      $forced = NestedArray::getValue($override, $path);
      $current = NestedArray::getValue($values, $path, $exists);
      $original = NestedArray::getValue($stored, $path, $was_stored);
      if (!$exists || $current !== $forced || ($was_stored && $original === $forced)) {
        continue;
      }
      if ($was_stored) {
        NestedArray::setValue($values, $path, $original);
      }
      else {
        NestedArray::unsetValue($values, $path);
      }
      $restored[] = implode('.', $path);
    }
    if ($restored) {
      $gateway->setStatus((bool) $values['status']);
      $gateway->set('configuration', is_array($values['configuration']) ? $values['configuration'] : []);
      ($this->logger)()->notice('Kept the stored @paths of payment gateway @gateway: the values being saved came from Environment Guard on the @environment environment.', [
        '@paths' => implode(', ', $restored),
        '@gateway' => (string) $gateway->id(),
        '@environment' => $policy->environment->name,
      ]);
    }
    return $restored;
  }

  /**
   * Entity builder for the gateway edit form: its values are deliberate.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityInterface $gateway
   *   The gateway built from the submitted form.
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function trustSubmitted(string $entity_type_id, EntityInterface $gateway, array &$form, FormStateInterface $form_state): void {
    self::$submitted ??= new \WeakMap();
    self::$submitted[$gateway] = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheSuffix(): string {
    // Called for every configuration load, so it must stay cheap and must not
    // read configuration itself. The environment alone keeps the config
    // factory's static cache of a gateway overridden for one environment
    // from being served to another in the same process.
    return 'environment_guard:' . $this->environmentResolver->getEnvironment()->key();
  }

  /**
   * {@inheritdoc}
   */
  public function createConfigObject($name, $collection = StorageInterface::DEFAULT_COLLECTION): ?StorableConfigBase {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata($name): CacheableMetadata {
    $metadata = new CacheableMetadata();
    if (str_starts_with((string) $name, self::PREFIX)) {
      // Anything rendered from a gateway changes when the policy changes, and
      // render caches copied from another environment must not match here.
      $metadata->addCacheTags(['config:environment_guard.settings']);
      $metadata->addCacheContexts(['environment_guard_environment']);
    }
    return $metadata;
  }

  /**
   * Works out the override for one gateway.
   *
   * @param string $name
   *   The configuration name.
   * @param array<mixed> $stored
   *   The stored configuration object.
   * @param \Drupal\environment_guard\Policy\Policy $policy
   *   The policy in force.
   *
   * @return array{stored: array<mixed>, settings: array<mixed>|null, configuration: array<mixed>, status: bool, live: list<array{path: string, label: string, prefix: string, source: string}>, handling: string, override: array<string, mixed>}
   *   See inspect().
   */
  private function evaluate(string $name, array $stored, Policy $policy): array {
    $settings = $this->settingsEntry($name);
    $layers = ['stored' => is_array($stored['configuration'] ?? NULL) ? $stored['configuration'] : []];
    $key_override = $this->keyOverride($name);
    if (is_array($key_override['configuration'] ?? NULL)) {
      $layers['key'] = $key_override['configuration'];
    }
    if (is_array($settings['configuration'] ?? NULL)) {
      $layers['settings.php'] = $settings['configuration'];
    }
    $configuration = NestedArray::mergeDeepArray(array_values($layers), TRUE);
    $status = is_array($settings) && array_key_exists('status', $settings) ? (bool) $settings['status'] : (bool) ($stored['status'] ?? TRUE);

    $live = [];
    foreach ($layers as $source => $layer) {
      foreach (CredentialScanner::findLive($layer) as $match) {
        $live[] = $match + ['source' => $source];
      }
    }
    foreach ($this->keyReferences($configuration) as $path => $value) {
      foreach (CredentialScanner::findLive([$path => $value]) as $match) {
        $live[] = $match + ['source' => 'key'];
      }
    }
    // Only a live key that is still in force decides; one that settings.php
    // replaces with a test key is reported, not acted on.
    $effective_live = array_filter($live, static fn (array $match): bool => self::inForce($match, $layers, $configuration));

    $plugin_id = is_string($stored['plugin'] ?? NULL) ? $stored['plugin'] : '';
    $definition = $this->definition($plugin_id);
    $modes = is_array($definition['modes'] ?? NULL) ? array_map('strval', array_keys($definition['modes'])) : [];
    $class = $definition['class'] ?? NULL;

    if (is_string($class) && is_a($class, self::MANUAL_INTERFACE, TRUE)) {
      $handling = $policy->payment->mode === PaymentMode::Disable ? self::OFF : self::KEEP;
    }
    elseif ($policy->payment->mode === PaymentMode::Disable
      || ($effective_live && $policy->payment->disableLiveCredentials)
      || !in_array('test', $modes, TRUE)
      || !$status) {
      $handling = self::DISABLE;
    }
    else {
      $handling = self::TEST;
    }

    $override = [];
    if ($handling === self::OFF) {
      $override = ['status' => FALSE];
    }
    elseif ($handling === self::DISABLE) {
      $blanked = self::blank($configuration);
      $test_modes = array_values(array_intersect(self::TEST_MODES, $modes));
      if ($test_modes) {
        $blanked['mode'] = $test_modes[0];
      }
      $override = ['status' => FALSE] + ($blanked ? ['configuration' => $blanked] : []);
    }
    elseif ($handling === self::TEST && ($configuration['mode'] ?? NULL) !== 'test') {
      $override = ['configuration' => ['mode' => 'test']];
    }

    return [
      'stored' => $stored,
      'settings' => $settings,
      'configuration' => $configuration,
      'status' => $status,
      'live' => $live,
      'handling' => $handling,
      'override' => $override,
    ];
  }

  /**
   * Whether a live match is still the value in force.
   *
   * @param array{path: string, source: string} $match
   *   The match.
   * @param array<string, array<mixed>> $layers
   *   The configuration layers.
   * @param array<mixed> $configuration
   *   The merged configuration.
   */
  private static function inForce(array $match, array $layers, array $configuration): bool {
    if ($match['source'] === 'key') {
      return TRUE;
    }
    $path = explode('.', $match['path']);
    $layer = $layers[$match['source']] ?? [];
    return NestedArray::getValue($layer, $path) === NestedArray::getValue($configuration, $path);
  }

  /**
   * Blank versions of every credential-bearing string value.
   *
   * @param array<mixed> $configuration
   *   The plugin configuration.
   * @param bool $top
   *   Whether this is the top level, where the structural keys live.
   *
   * @return array<mixed>
   *   The same paths, with each string replaced by an empty string.
   */
  private static function blank(array $configuration, bool $top = TRUE): array {
    $blanked = [];
    foreach ($configuration as $key => $value) {
      if ($top && in_array((string) $key, self::STRUCTURAL_KEYS, TRUE)) {
        continue;
      }
      if (is_array($value)) {
        if ($nested = self::blank($value, FALSE)) {
          $blanked[$key] = $nested;
        }
      }
      elseif (is_string($value) && $value !== '') {
        $blanked[$key] = '';
      }
    }
    return $blanked;
  }

  /**
   * The settings.php entry for a gateway, as settings.php wrote it.
   *
   * @return array<mixed>|null
   *   The entry.
   */
  private function settingsEntry(string $name): ?array {
    if (isset($this->settingsEntries[$name])) {
      return $this->settingsEntries[$name];
    }
    $entry = $GLOBALS['config'][$name] ?? NULL;
    return is_array($entry) ? $entry : NULL;
  }

  /**
   * Removes from $GLOBALS['config'] what the override sets.
   *
   * The config factory applies settings.php overrides after module
   * overrides, and reads them right after this override returns.
   *
   * @param string $name
   *   The configuration name.
   * @param array<mixed> $override
   *   The override.
   */
  private function neutralizeSettings(string $name, array $override): void {
    if (!isset($GLOBALS['config'][$name]) || !is_array($GLOBALS['config'][$name])) {
      return;
    }
    $this->settingsEntries[$name] ??= $GLOBALS['config'][$name];
    foreach (self::leafPaths($override) as $path) {
      NestedArray::unsetValue($GLOBALS['config'][$name], $path);
    }
    $this->neutralized[$name] = $GLOBALS['config'][$name];
  }

  /**
   * Every path to a non-array value.
   *
   * @param array<mixed> $data
   *   The data.
   *
   * @return list<list<string|int>>
   *   Paths.
   */
  private static function leafPaths(array $data): array {
    $paths = [];
    foreach ($data as $key => $value) {
      if (is_array($value) && $value) {
        foreach (self::leafPaths($value) as $path) {
          $paths[] = array_merge([$key], $path);
        }
      }
      else {
        $paths[] = [$key];
      }
    }
    return $paths;
  }

  /**
   * What the Key module's configuration override sets for a gateway.
   *
   * @return array<mixed>
   *   The override, or an empty array.
   */
  private function keyOverride(string $name): array {
    if ($this->keyOverrides === NULL) {
      return [];
    }
    $overrides = ($this->keyOverrides)()->loadOverrides([$name]);
    return is_array($overrides[$name] ?? NULL) ? $overrides[$name] : [];
  }

  /**
   * Configuration values that name a Key module key, with the key's value.
   *
   * Some gateways store a key's ID and read its value only when they call
   * the provider.
   *
   * @param array<mixed> $configuration
   *   The plugin configuration.
   * @param string $prefix
   *   The path so far.
   *
   * @return array<string, string>
   *   Key values keyed by the dotted configuration path.
   */
  private function keyReferences(array $configuration, string $prefix = ''): array {
    if ($this->keyRepository === NULL) {
      return [];
    }
    $found = [];
    foreach ($configuration as $key => $value) {
      $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
      if (is_array($value)) {
        $found += $this->keyReferences($value, $path);
      }
      elseif (is_string($value) && preg_match('/^[a-z0-9_]{1,128}$/', $value) === 1 && ($key_value = $this->keyValue($value)) !== NULL) {
        $found[$path] = $key_value;
      }
    }
    return $found;
  }

  /**
   * A Key module key's value, or NULL when no key has that ID.
   */
  private function keyValue(string $id): ?string {
    if (!array_key_exists($id, $this->keyValues)) {
      $repository = $this->keyRepository ? ($this->keyRepository)() : NULL;
      $key = is_object($repository) && method_exists($repository, 'getKey') ? $repository->getKey($id) : NULL;
      $value = is_object($key) && method_exists($key, 'getKeyValue') ? $key->getKeyValue() : NULL;
      $this->keyValues[$id] = is_string($value) ? $value : NULL;
    }
    return $this->keyValues[$id];
  }

  /**
   * A gateway plugin's definition as an array.
   *
   * @return array<mixed>
   *   The definition, or an empty array when it cannot be read.
   */
  private function definition(string $plugin_id): array {
    if ($plugin_id === '' || isset($this->resolving[$plugin_id])) {
      // Re-entered while the plugin manager builds its definitions (an alter
      // hook loading a gateway): an empty definition has no test mode, so the
      // answer is the protective one.
      return [];
    }
    $this->resolving[$plugin_id] = TRUE;
    try {
      $definition = ($this->gatewayManager)()->getDefinition($plugin_id, FALSE);
    }
    finally {
      unset($this->resolving[$plugin_id]);
    }
    if (is_object($definition) && method_exists($definition, 'get')) {
      $definition = $definition->get();
    }
    return is_array($definition) ? $definition : [];
  }

}
