<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Functional;

use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Controller\ReportController;
use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Form\AcknowledgeForm;
use Drupal\environment_guard\Form\ActivityResetForm;
use Drupal\environment_guard\Marker\CloneMarker;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

// cspell:ignore النسخ
/**
 * Tests the report, its two confirm forms and the status report entry.
 */
#[CoversClass(ReportController::class)]
#[CoversClass(ActivityResetForm::class)]
#[CoversClass(AcknowledgeForm::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class ReportTest extends EnvironmentGuardBrowserTestBase {

  /**
   * {@inheritdoc}
   *
   * The page caches are listed because the report's cacheability is
   * asserted, and Drupal 12's testing profile no longer installs them.
   */
  protected static $modules = ['environment_guard', 'environment_guard_test', 'dynamic_page_cache', 'page_cache'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser([
      'administer environment guard',
      'view environment guard report',
      'administer site configuration',
    ]));
  }

  /**
   * The report shows the environment, the findings and the policy.
   */
  public function testReport(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']],
      'http' => ['mode' => 'denylist', 'denied_hosts' => ['erp.example.com']],
    ]);
    $this->drupalGet('/admin/reports/environment-guard');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->elementTextContains('css', '.environment-guard-summary', 'dev');
    $session->elementTextContains('css', '.environment-guard-summary', 'Development policy');
    $session->elementTextContains('css', '.environment-guard-summary', 'settings.php');
    $session->pageTextContains('Post-clone check');
    $session->pageTextContains('Development environment dev, identified by settings.php');
    $session->pageTextContains('Reroute to: qa@example.test');
    $session->pageTextContains('Refused: erp.example.com');
    $session->pageTextContains('Nothing has been stopped or changed yet.');
    $session->linkExists('Change the policy');
    // Severity is spelled out, never shown by color alone.
    $session->elementExists('xpath', '//span[contains(@class, "environment-guard-severity--ok") and normalize-space(.)="OK"]');
    // The page reflects live state and is never cached.
    $this->assertStringStartsWith('UNCACHEABLE', (string) $this->getSession()->getResponseHeader('X-Drupal-Dynamic-Cache'));

    // Once mail is blocked, the reroute address left in the stored policy
    // receives nothing, so the report does not list it as if it were in use.
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@example.com']]]);
    $this->drupalGet('/admin/reports/environment-guard');
    $session->pageTextContains('Always delivered to: *@example.com');
    $session->pageTextNotContains('qa@example.test');

    // A refused host that settings.php wrote as a URL matches nothing: the
    // check names it, and the policy table lists only what is refused.
    $this->writeSettings([
      'config' => [
        'environment_guard.settings' => [
          'policies' => [
            'development' => [
              'http' => [
                'denied_hosts' => (object) [
                  'value' => ['erp.example.com', 'https://crm.example.com/api'],
                  'required' => TRUE,
                ],
              ],
            ],
          ],
        ],
      ],
    ]);
    $this->drupalGet('/admin/reports/environment-guard');
    $session->pageTextContains('1 refused host pattern is not valid, so the host it names can still be called');
    $session->elementTextEquals('xpath', '//li[starts-with(normalize-space(.), "Refused:")]', 'Refused: erp.example.com');
  }

  /**
   * Values from the environment are escaped.
   */
  public function testEscaping(): void {
    $this->setSiteEnvironment(['environment' => '<script>alert("x")</script>', 'type' => 'development']);
    $this->drupalGet('/admin/reports/environment-guard');
    $this->assertSession()->responseNotContains('<script>alert("x")</script>');
    $this->assertSession()->responseContains('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;');
  }

  /**
   * Activity is listed and can be reset after confirming.
   */
  public function testActivityReset(): void {
    $recorder = $this->container->get('environment_guard.activity');
    $recorder->record(ActivityRecorder::HTTP_BLOCKED, 'erp.example.com', new Environment('dev', EnvironmentType::Development, 'settings'), 'x');
    $recorder->destruct();

    $this->drupalGet('/admin/reports/environment-guard');
    $session = $this->assertSession();
    $session->pageTextContains('Outbound request blocked');
    $session->pageTextContains('erp.example.com');
    $this->clickLink('Reset the counters');
    $session->pageTextContains('Reset the Environment Guard activity counters?');
    $this->submitForm([], 'Reset');
    $session->pageTextContains('The activity counters were reset.');
    $session->pageTextContains('Nothing has been stopped or changed yet.');
  }

  /**
   * A database from production is flagged until acknowledged.
   */
  public function testAcknowledgeMove(): void {
    $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->set('marker', [
      'name' => 'live',
      'type' => 'production',
      'recorded' => 1700000000,
    ]);
    $this->drupalGet('/admin/reports/environment-guard');
    $session = $this->assertSession();
    $session->pageTextContains('This database was last used on live (Production) and is now on dev');
    // Until then the policy table and the check say what actually happens:
    // work outside core is held, whatever the policy lists.
    $session->pageTextContains('Modules outside core held until the database move is acknowledged');
    $session->pageTextContains('Queues outside core held until the database move is acknowledged');
    $session->pageTextContains('cron jobs and queues outside core held until the database move is acknowledged');
    $this->clickLink('Acknowledge the database move');
    $this->submitForm([], 'Acknowledge');
    $session->pageTextContains('The database move was acknowledged.');
    $session->pageTextNotContains('This database was last used on live');
    $session->linkNotExists('Acknowledge the database move');
    $session->pageTextNotContains('held until the database move is acknowledged');
    $marker = $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->get('marker');
    $this->assertSame('dev', $marker['name']);
  }

  /**
   * The status report carries one entry with the worst findings.
   */
  public function testStatusReport(): void {
    $this->setSiteEnvironment(['environment' => 'mystery']);
    $this->drupalGet('/admin/reports/status');
    $session = $this->assertSession();
    $session->pageTextContains('Environment Guard');
    $session->pageTextContains('Unknown environment: lockdown policy in force');
    $session->pageTextContains('Danger: The environment could not be determined, so the lockdown policy is in force');
    $session->linkExists('View the Environment Guard report');

    $this->setSiteEnvironment(['environment' => 'live', 'type' => 'production']);
    $this->drupalGet('/admin/reports/status');
    $session->pageTextContains('Production environment live');
  }

  /**
   * The report works in a right-to-left language and is translatable.
   */
  public function testRightToLeftTranslated(): void {
    $this->container->get('module_installer')->install(['locale']);
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $storage = $this->container->get('locale.storage');
    $source = $storage->createString(['source' => 'Post-clone check', 'context' => ''])->save();
    $storage->createTranslation(['lid' => $source->getId(), 'language' => 'ar', 'translation' => 'فحص بعد النسخ'])->save();

    $this->drupalGet('/ar/admin/reports/environment-guard');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->elementAttributeContains('css', 'html', 'dir', 'rtl');
    $session->pageTextContains('فحص بعد النسخ');
    $session->pageTextContains('Development environment dev');
  }

  /**
   * The help page explains the module.
   */
  public function testHelp(): void {
    $this->container->get('module_installer')->install(['help']);
    $this->drupalLogin($this->drupalCreateUser(['access help pages']));
    $this->drupalGet('/admin/help/environment_guard');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Environment Guard keeps copies of a production site');
    $this->assertSession()->pageTextContains("\$settings['environment_guard']['environment'] = 'live';");
  }

}
