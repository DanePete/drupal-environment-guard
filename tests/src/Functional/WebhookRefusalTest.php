<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Functional;

use Drupal\environment_guard\EventSubscriber\WebhookGuardSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests refusing webhook routes over real HTTP.
 */
#[CoversClass(WebhookGuardSubscriber::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class WebhookRefusalTest extends EnvironmentGuardBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['environment_guard', 'environment_guard_test', 'page_cache'];

  /**
   * Whether the test webhook controller ran.
   */
  private function processed(): bool {
    $state = $this->container->get('state');
    $state->resetCache();
    return (bool) $state->get('environment_guard_test.webhook_processed', FALSE);
  }

  /**
   * A refused route never reaches its controller and is never cached.
   */
  public function testRefused(): void {
    $this->setPolicy('development', [
      'webhooks' => ['refused_routes' => ['environment_guard_test.web*'], 'status_code' => 403],
    ]);
    $session = $this->assertSession();
    foreach ([1, 2] as $attempt) {
      $this->drupalGet('/environment-guard-test/webhook');
      $session->statusCodeEquals(403);
      $session->responseContains('This environment does not accept this webhook.');
      $session->responseHeaderEquals('X-Environment-Guard', 'refused');
      $session->responseHeaderNotEquals('X-Drupal-Cache', 'HIT');
      $this->assertStringContainsString('no-store', (string) $this->getSession()->getResponseHeader('Cache-Control'), "Attempt $attempt");
    }
    $this->assertFalse($this->processed());

    // Unrelated routes are untouched and still cacheable.
    $this->drupalGet('/environment-guard-test/page');
    $session->statusCodeEquals(200);
    $this->drupalGet('/environment-guard-test/page');
    $session->responseHeaderEquals('X-Drupal-Cache', 'HIT');
  }

  /**
   * Acknowledge-and-drop answers 202 without processing.
   */
  public function testAcknowledgeAndDrop(): void {
    $this->setPolicy('development', [
      'webhooks' => ['refused_routes' => ['environment_guard_test.webhook'], 'status_code' => 202],
    ]);
    $this->drupalGet('/environment-guard-test/webhook');
    $this->assertSession()->statusCodeEquals(202);
    $this->assertFalse($this->processed());
  }

  /**
   * POST requests from a provider are refused the same way.
   */
  public function testPost(): void {
    $this->setPolicy('development', [
      'webhooks' => ['refused_routes' => ['environment_guard_test.webhook'], 'status_code' => 410],
    ]);
    $response = $this->getHttpClient()->request('POST', $this->buildUrl('/environment-guard-test/webhook'), [
      'http_errors' => FALSE,
      'json' => ['type' => 'payment_intent.succeeded', 'data' => ['order_id' => '1001']],
    ]);
    $this->assertSame(410, $response->getStatusCode());
    $this->assertFalse($this->processed());
  }

  /**
   * Production processes the webhook.
   */
  public function testProductionUntouched(): void {
    $this->setPolicy('development', ['webhooks' => ['refused_routes' => ['*'], 'status_code' => 403]]);
    $this->setSiteEnvironment(['environment' => 'live', 'type' => 'production']);
    $this->drupalGet('/environment-guard-test/webhook');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('webhook processed');
    $this->assertSession()->responseHeaderDoesNotExist('X-Environment-Guard');
    $this->assertTrue($this->processed());
  }

  /**
   * Lockdown refuses Commerce notifications and every listed route.
   */
  public function testLockdown(): void {
    $this->setPolicy('staging', [
      'webhooks' => ['refused_routes' => ['environment_guard_test.webhook'], 'status_code' => 202],
    ]);
    $this->setSiteEnvironment(['environment' => 'mystery']);
    $this->drupalGet('/environment-guard-test/webhook');
    $this->assertSession()->statusCodeEquals(403);
    $this->assertFalse($this->processed());
  }

}
