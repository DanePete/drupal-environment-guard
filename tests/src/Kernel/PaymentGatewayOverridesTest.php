<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Site\Settings;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\environment_guard\Check\PaymentGatewayCheck;
use Drupal\environment_guard\Hook\FormHooks;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\Tests\environment_guard\FakeEnvironmentVariables;
use Drupal\Tests\environment_guard\Traits\EnvironmentGuardTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests forcing Commerce payment gateways into test mode or off.
 */
#[CoversClass(PaymentGatewayOverrides::class)]
#[CoversClass(PaymentGatewayCheck::class)]
#[CoversClass(FormHooks::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class PaymentGatewayOverridesTest extends OrderKernelTestBase {

  use EnvironmentGuardTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'commerce_payment',
    'commerce_payment_example',
    'environment_guard',
    'environment_guard_test',
    'environment_guard_commerce_test',
  ];

  /**
   * A made-up key in a live format.
   */
  private const LIVE_KEY = 'sk_live_AcmeMadeUpKey0123456789';

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('environment_guard.variables', FakeEnvironmentVariables::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    FakeEnvironmentVariables::$values = [];
    parent::setUp();
    $this->installSchema('environment_guard', ['environment_guard_activity']);
    $this->installEntitySchema('commerce_payment');
    $this->installEntitySchema('commerce_payment_method');
    $this->installConfig(['commerce_payment', 'environment_guard']);

    // Stored as production would store them.
    PaymentGateway::create([
      'id' => 'card',
      'label' => 'Card',
      'plugin' => 'example_onsite',
      'configuration' => ['api_key' => 'acme-test-key', 'mode' => 'live', 'payment_method_types' => ['credit_card']],
    ])->save();
    PaymentGateway::create([
      'id' => 'live_keyed',
      'label' => 'Live keyed',
      'plugin' => 'example_onsite',
      'configuration' => ['api_key' => self::LIVE_KEY, 'mode' => 'test', 'payment_method_types' => ['credit_card']],
    ])->save();
    PaymentGateway::create([
      'id' => 'sandbox_style',
      'label' => 'Sandbox style',
      'plugin' => 'environment_guard_sandbox_production',
      'configuration' => ['mode' => 'production'],
    ])->save();
    PaymentGateway::create([
      'id' => 'cash',
      'label' => 'Cash on delivery',
      'plugin' => 'manual',
      'configuration' => ['mode' => 'n/a', 'instructions' => ['value' => 'Pay the driver.', 'format' => 'plain_text']],
    ])->save();
    $this->setEnvironment('development', 'dev');
  }

  /**
   * Loads a gateway as checkout would.
   */
  private function gateway(string $id): PaymentGatewayInterface {
    $this->container->get('entity_type.manager')->getStorage('commerce_payment_gateway')->resetCache();
    $gateway = PaymentGateway::load($id);
    $this->assertInstanceOf(PaymentGatewayInterface::class, $gateway);
    return $gateway;
  }

  /**
   * The gateway storage.
   */
  private function gatewayStorage(): ConfigEntityStorageInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_payment_gateway');
    $this->assertInstanceOf(ConfigEntityStorageInterface::class, $storage);
    return $storage;
  }

  /**
   * Loads a gateway as its edit form does, without overrides.
   */
  private function storedGateway(string $id): PaymentGatewayInterface {
    $gateway = $this->gatewayStorage()->loadOverrideFree($id);
    $this->assertInstanceOf(PaymentGatewayInterface::class, $gateway);
    return $gateway;
  }

  /**
   * The mode stored for a gateway.
   */
  private function storedMode(string $id): string {
    $data = $this->container->get('config.storage')->read(PaymentGatewayOverrides::PREFIX . $id);
    $this->assertIsArray($data);
    return $data['configuration']['mode'];
  }

  /**
   * Live gateways run in test mode; nothing is written.
   */
  public function testForcedIntoTestMode(): void {
    $gateway = $this->gateway('card');
    $this->assertTrue($gateway->status());
    $this->assertSame('test', $gateway->getPluginConfiguration()['mode']);
    $this->assertSame('test', $gateway->getPlugin()->getMode());
    $this->assertSame('live', $this->storedMode('card'), 'The stored value is unchanged.');

    $stored = $this->storedGateway('card');
    $this->assertSame('live', $stored->getPluginConfiguration()['mode'], 'Edit forms load the stored value.');
    $stored->save();
    $this->assertSame('live', $this->storedMode('card'), 'Saving from the edit form keeps production\'s value.');

    $config = $this->container->get('config.factory')->get(PaymentGatewayOverrides::PREFIX . 'card');
    $this->assertContains('environment_guard_environment', $config->getCacheContexts());
    $this->assertContains('config:environment_guard.settings', $config->getCacheTags());
  }

  /**
   * Live-format credentials disable the gateway, even in test mode.
   */
  public function testLiveCredentialsDisable(): void {
    $this->assertFalse($this->gateway('live_keyed')->status());
    $enabled = $this->container->get('entity_type.manager')->getStorage('commerce_payment_gateway')->loadByProperties(['status' => TRUE]);
    $this->assertArrayNotHasKey('live_keyed', $enabled, 'Checkout does not offer it.');
    $this->assertArrayHasKey('card', $enabled);

    $this->setPolicy('development', ['payment' => ['mode' => 'test', 'disable_live_credentials' => FALSE]]);
    $gateway = $this->gateway('live_keyed');
    $this->assertTrue($gateway->status());
    $this->assertSame('test', $gateway->getPluginConfiguration()['mode']);
    $findings = $this->findings();
    $this->assertSame('error', $findings['payment.live_credentials']['severity']);
    $this->assertStringContainsString('sk_live_', $findings['payment.live_credentials']['title']);
    $this->assertStringNotContainsString(self::LIVE_KEY, implode(' ', $findings['payment.live_credentials']), 'The key itself is never shown.');
  }

  /**
   * A gateway without a "test" mode is disabled; manual gateways are kept.
   */
  public function testOtherModes(): void {
    $this->assertFalse($this->gateway('sandbox_style')->status());
    $cash = $this->gateway('cash');
    $this->assertTrue($cash->status());
    $this->assertSame('n/a', $cash->getPluginConfiguration()['mode']);
  }

  /**
   * The disable mode turns every gateway off, manual ones included.
   */
  public function testDisable(): void {
    $this->setPolicy('development', ['payment' => ['mode' => 'disable', 'disable_live_credentials' => TRUE]]);
    foreach (['card', 'live_keyed', 'sandbox_style', 'cash'] as $id) {
      $this->assertFalse($this->gateway($id)->status(), $id);
    }
  }

  /**
   * Keeping the stored mode leaves gateways alone, and the check objects.
   */
  public function testAllow(): void {
    $this->setPolicy('development', ['payment' => ['mode' => 'allow', 'disable_live_credentials' => TRUE]]);
    $this->assertSame('live', $this->gateway('card')->getPluginConfiguration()['mode']);
    $this->assertTrue($this->gateway('live_keyed')->status());
    $findings = $this->findings();
    $this->assertSame('error', $findings['payment.live_outside_production']['severity']);
  }

  /**
   * Lockdown disables every gateway.
   */
  public function testLockdown(): void {
    $this->setUnknownEnvironment();
    foreach (['card', 'cash'] as $id) {
      $this->assertFalse($this->gateway($id)->status(), $id);
    }
  }

  /**
   * A settings.php line cannot make a gateway live; the check names it.
   *
   * Settings overrides normally win over module overrides, so the guard
   * takes out of $config what it overrules, and remembers the line for the
   * report.
   */
  public function testSettingsOverrideIsNeutralized(): void {
    $name = PaymentGatewayOverrides::PREFIX . 'card';
    $GLOBALS['config'][$name]['configuration']['mode'] = 'live';
    $GLOBALS['config'][$name]['configuration']['display_label'] = 'Pay by card';
    $this->resetGuard();
    $gateway = $this->gateway('card');
    $this->assertSame('test', $gateway->getPluginConfiguration()['mode']);
    $this->assertSame('Pay by card', $gateway->getPluginConfiguration()['display_label'], 'What the guard does not overrule still applies.');
    $this->assertSame(['configuration' => ['display_label' => 'Pay by card']], $GLOBALS['config'][$name]);

    $finding = $this->findings()['payment.settings_override'];
    $this->assertSame('error', $finding['severity']);
    $this->assertStringContainsString('would make Card reach the live provider', $finding['title']);

    // A line that only sets test values is reported, not a danger.
    $GLOBALS['config'][$name] = ['configuration' => ['mode' => 'test', 'api_key' => 'acme-other-test-key']];
    $this->resetGuard();
    $finding = $this->findings()['payment.settings_override'];
    $this->assertSame('warning', $finding['severity']);
    $this->assertStringContainsString('runs in test mode here', $finding['title']);
    $this->assertSame('acme-other-test-key', $this->gateway('card')->getPluginConfiguration()['api_key']);
    unset($GLOBALS['config'][$name]);
  }

  /**
   * Static caches of an overridden gateway stay apart per environment.
   *
   * The config factory keys its static cache by every override's cache
   * suffix; without the environment in this one, a process that changes
   * environment (a test, a long-running worker reloading settings) would be
   * handed the other environment's gateway.
   */
  public function testCacheSuffixSeparatesEnvironments(): void {
    $factory = $this->container->get('config.factory');
    $name = PaymentGatewayOverrides::PREFIX . 'card';
    $this->assertSame('test', $factory->get($name)->get('configuration.mode'));

    // Only the environment changes; the config factory keeps its cache.
    $this->setGuardSettingsWithoutReset(['environment' => 'live', 'type' => 'production']);
    $this->assertSame('live', $factory->get($name)->get('configuration.mode'), 'Production is not served the copy\'s gateway.');
    $this->setGuardSettingsWithoutReset(['environment' => 'dev', 'type' => 'development']);
    $this->assertSame('test', $factory->get($name)->get('configuration.mode'));
  }

  /**
   * Changes the declared environment, leaving the config factory's cache.
   *
   * @param array<string, string> $guard
   *   The $settings['environment_guard'] array.
   */
  private function setGuardSettingsWithoutReset(array $guard): void {
    $settings = Settings::getAll();
    $settings['environment_guard'] = $guard;
    new Settings($settings);
    $this->container->get('environment_guard.environment_resolver')->reset();
    $this->container->get('environment_guard.policy_resolver')->reset();
  }

  /**
   * Saving a gateway loaded with the override stores nothing it changed.
   */
  public function testOverrideIsNeverStored(): void {
    foreach (['card', 'live_keyed', 'sandbox_style'] as $id) {
      $before = $this->container->get('config.storage')->read(PaymentGatewayOverrides::PREFIX . $id);
      $gateway = $this->gateway($id);
      $gateway->set('label', 'Renamed ' . $id);
      $gateway->save();
      $after = $this->container->get('config.storage')->read(PaymentGatewayOverrides::PREFIX . $id);
      $this->assertIsArray($before);
      $this->assertIsArray($after);
      $this->assertSame('Renamed ' . $id, $after['label'], 'The real change is saved.');
      $this->assertSame($before['status'], $after['status'], $id);
      // Saving adds the plugin's defaults; every stored value is unchanged.
      $this->assertSame($before['configuration'], array_intersect_key($after['configuration'], $before['configuration']), $id);
    }

    // A deliberate change on a loaded gateway is kept.
    $gateway = $this->gateway('card');
    $configuration = $gateway->getPluginConfiguration();
    $configuration['api_key'] = 'acme-rotated-test-key';
    $gateway->setPluginConfiguration($configuration);
    $gateway->save();
    $after = $this->container->get('config.storage')->read(PaymentGatewayOverrides::PREFIX . 'card');
    $this->assertIsArray($after);
    $this->assertSame('acme-rotated-test-key', $after['configuration']['api_key']);
    $this->assertSame('live', $after['configuration']['mode'], 'Test mode still was not stored.');
  }

  /**
   * What a person submits on the edit form is saved as submitted.
   */
  public function testEditFormSubmissionIsKept(): void {
    $form = $this->container->get('entity.form_builder')->getForm($this->storedGateway('card'), 'edit');
    $this->assertContains([PaymentGatewayOverrides::class, 'trustSubmitted'], $form['#entity_builders']);

    // The administrator really does switch the copy's gateway to test mode;
    // EntityForm::buildEntity() runs the builder on what it saves.
    $gateway = $this->storedGateway('card');
    $configuration = $gateway->getPluginConfiguration();
    $configuration['mode'] = 'test';
    $gateway->setPluginConfiguration($configuration);
    PaymentGatewayOverrides::trustSubmitted('commerce_payment_gateway', $gateway, $form, new FormState());
    $gateway->save();
    $this->assertSame('test', $this->storedMode('card'));

    // Without the form, the same value would have been the override's.
    $configuration['mode'] = 'live';
    $gateway->setPluginConfiguration($configuration);
    $gateway->save();
    $untrusted = $this->storedGateway('card');
    $configuration['mode'] = 'test';
    $untrusted->setPluginConfiguration($configuration);
    $untrusted->save();
    $this->assertSame('live', $this->storedMode('card'));
  }

  /**
   * Configuration imports are saved as imported.
   */
  public function testSyncingIsKept(): void {
    $gateway = $this->storedGateway('card');
    $configuration = $gateway->getPluginConfiguration();
    $configuration['mode'] = 'test';
    $gateway->setPluginConfiguration($configuration);
    $gateway->setSyncing(TRUE);
    $gateway->save();
    $this->assertSame('test', $this->storedMode('card'));
  }

  /**
   * The edit form says what checkout really does on this environment.
   */
  public function testEditFormNotice(): void {
    $form = $this->container->get('entity.form_builder')->getForm($this->storedGateway('card'), 'edit');
    $this->assertArrayHasKey('environment_guard_notice', $form);
    $notice = (string) $form['environment_guard_notice']['#message_list']['warning'][0];
    $this->assertStringContainsString('test mode', $notice);
    $this->assertContains('environment_guard_environment', $form['#cache']['contexts']);

    $form = $this->container->get('entity.form_builder')->getForm($this->storedGateway('live_keyed'), 'edit');
    $this->assertStringContainsString('disables', (string) $form['environment_guard_notice']['#message_list']['warning'][0]);

    $this->setEnvironment('production', 'live');
    $form = $this->container->get('entity.form_builder')->getForm($this->storedGateway('card'), 'edit');
    $this->assertArrayNotHasKey('environment_guard_notice', $form);
  }

  /**
   * Production loads gateways exactly as stored.
   */
  public function testProductionUntouched(): void {
    $this->setEnvironment('production', 'live');
    $this->assertSame('live', $this->gateway('card')->getPluginConfiguration()['mode']);
    $this->assertTrue($this->gateway('live_keyed')->status());
    $this->assertTrue($this->gateway('sandbox_style')->status());
    $override = $this->container->get('environment_guard.payment_gateway_overrides');
    $this->assertInstanceOf(PaymentGatewayOverrides::class, $override);
    $this->assertSame([], $override->loadOverrides([
      PaymentGatewayOverrides::PREFIX . 'card',
      PaymentGatewayOverrides::PREFIX . 'live_keyed',
    ]));
    foreach ($this->container->get('config.storage')->readMultiple($this->container->get('config.storage')->listAll(PaymentGatewayOverrides::PREFIX)) as $name => $data) {
      $loaded = $this->container->get('config.factory')->get($name)->get();
      $this->assertSame($data, $loaded, $name);
    }
    $findings = $this->findings();
    $this->assertArrayNotHasKey('payment.live_outside_production', $findings);
  }

  /**
   * The override is registered only with Commerce Payment.
   */
  public function testRegisteredWithCommerce(): void {
    $this->assertContains('environment_guard.payment_gateway_overrides', $this->container->getServiceIds());
  }

  /**
   * Runs the payment check.
   *
   * @return array<string, array{id: string, check: string, severity: string, title: string, description: string}>
   *   Findings keyed by ID.
   */
  private function findings(): array {
    $this->resetGuard();
    $findings = [];
    foreach ($this->container->get('environment_guard.check.payment')->run() as $finding) {
      $findings[$finding->id] = $finding->toArray();
    }
    return $findings;
  }

}
