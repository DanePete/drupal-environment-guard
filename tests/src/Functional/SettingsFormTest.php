<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Functional;

use Drupal\environment_guard\Form\SettingsForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings form.
 */
#[CoversClass(SettingsForm::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class SettingsFormTest extends EnvironmentGuardBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser(['administer environment guard', 'view environment guard report']));
  }

  /**
   * The form lists this site's cron jobs and queues and saves a policy.
   */
  public function testSave(): void {
    $this->drupalGet('/admin/config/development/environment-guard');
    $session = $this->assertSession();
    $session->pageTextContains('This site is the Development environment dev.');
    $session->fieldExists('policies[development][cron][disabled_modules][environment_guard_test]');
    $session->fieldExists('policies[development][cron][disabled_queues][environment_guard_test_sync]');
    $session->fieldNotExists('policies[development][cron][disabled_modules][environment_guard]');
    // Commerce is optional; the form says when its settings take effect.
    $session->pageTextContains('Takes effect once Commerce Payment is installed.');

    $this->submitForm([
      'policies[development][mail][mode]' => 'reroute',
      'policies[development][mail][reroute_to]' => "qa@example.test\r\ndev@example.test, qa@example.test",
      'policies[development][mail][allowed_recipients]' => "*@acme.example",
      'policies[development][mail][subject_prefix]' => '[dev] ',
      'policies[development][http][mode]' => 'denylist',
      'policies[development][http][denied_hosts]' => "erp.example.com\n*.payments.example\n\n",
      'policies[development][cron][disabled_modules][environment_guard_test]' => TRUE,
      'policies[development][cron][disabled_modules_other]' => 'acme_*',
      'policies[development][cron][disabled_queues][environment_guard_test_sync]' => TRUE,
      'policies[development][cron][quarantine_after_clone]' => FALSE,
      'policies[development][payment][mode]' => 'test',
      'policies[development][payment][disable_live_credentials]' => FALSE,
      'policies[development][webhooks][refused_routes]' => "commerce_payment.notify\nenvironment_guard_test.webhook\nacme.missing",
      'policies[development][webhooks][status_code]' => '202',
    ], 'Save configuration');
    $session->pageTextContains('The configuration options have been saved.');
    // Commerce is not installed here, so its route is unknown too.
    $session->pageTextContains('No route is currently named commerce_payment.notify, acme.missing.');

    $this->container->get('config.factory')->reset();
    $row = $this->config('environment_guard.settings')->get('policies.development');
    $this->assertSame([
      'mail' => [
        'mode' => 'reroute',
        'reroute_to' => ['qa@example.test', 'dev@example.test'],
        'allowed_recipients' => ['*@acme.example'],
        'subject_prefix' => '[dev] ',
      ],
      'http' => [
        'mode' => 'denylist',
        'allowed_hosts' => [],
        'denied_hosts' => ['erp.example.com', '*.payments.example'],
      ],
      'cron' => [
        'disabled_modules' => ['environment_guard_test', 'acme_*'],
        'disabled_queues' => ['environment_guard_test_sync'],
        'quarantine_after_clone' => FALSE,
      ],
      'payment' => [
        'mode' => 'test',
        'disable_live_credentials' => FALSE,
      ],
      'webhooks' => [
        'refused_routes' => ['commerce_payment.notify', 'environment_guard_test.webhook', 'acme.missing'],
        'status_code' => 202,
      ],
    ], $row);

    // Saved values come back: checked boxes and the remaining patterns.
    $this->drupalGet('/admin/config/development/environment-guard');
    $session->checkboxChecked('policies[development][cron][disabled_modules][environment_guard_test]');
    $session->fieldValueEquals('policies[development][cron][disabled_modules_other]', 'acme_*');
    $session->fieldValueEquals('policies[development][mail][reroute_to]', "qa@example.test\ndev@example.test");
    $session->checkboxNotChecked('policies[development][cron][quarantine_after_clone]');
    $session->checkboxChecked('policies[staging][cron][quarantine_after_clone]');
    // Other environments were saved unchanged.
    $this->assertSame('block', $this->config('environment_guard.settings')->get('policies.staging.mail.mode'));
  }

  /**
   * Invalid input is refused with messages that name the environment.
   */
  public function testValidation(): void {
    $this->drupalGet('/admin/config/development/environment-guard');
    $this->submitForm([
      'policies[staging][mail][mode]' => 'reroute',
      'policies[staging][mail][reroute_to]' => '',
      'policies[development][mail][mode]' => 'reroute',
      'policies[development][mail][reroute_to]' => 'not-an-address',
      'policies[development][mail][allowed_recipients]' => 'everyone',
      'policies[development][http][denied_hosts]' => 'https://erp.example.com/api',
      'policies[development][cron][disabled_modules_other]' => 'acme erp',
      'policies[development][webhooks][refused_routes]' => 'commerce payment',
    ], 'Save configuration');
    $session = $this->assertSession();
    $session->pageTextContains('Staging: enter at least one address to reroute to, or choose to block mail.');
    $session->pageTextContains('Development: not-an-address is not a valid email address.');
    $session->pageTextContains('Development: everyone is not an address or an address pattern such as *@example.com.');
    $session->pageTextContains('Development: https://erp.example.com/api is not a host pattern.');
    $session->pageTextContains('Development: acme erp is not a valid name.');
    $session->pageTextContains('Development: commerce payment is not a valid route name.');
    $session->pageTextNotContains('The configuration options have been saved.');
    $this->container->get('config.factory')->reset();
    $this->assertSame('block', $this->config('environment_guard.settings')->get('policies.development.mail.mode'));
  }

  /**
   * Under lockdown the form says these settings do not apply here.
   */
  public function testLockdownNotice(): void {
    $this->setSiteEnvironment(['environment' => 'mystery']);
    $this->drupalGet('/admin/config/development/environment-guard');
    $this->assertSession()->pageTextContains('This environment could not be identified, so the built-in lockdown policy is in force here');
  }

}
