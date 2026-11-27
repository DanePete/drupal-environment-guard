<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\Tests\environment_guard\Traits\OptionalModuleTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the mail guard with Mail System choosing the sender per module.
 *
 * A per-module Mail System entry must not let a module's mail past the
 * policy: the guard runs in hook_mail_alter(), before Mail System picks the
 * formatter and sender.
 */
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class MailsystemIntegrationTest extends EnvironmentGuardKernelTestBase {

  use AssertMailTrait;
  use OptionalModuleTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'filter', 'mailsystem', 'environment_guard', 'environment_guard_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    static::skipUnlessModulesUsable(['mailsystem']);
    parent::setUp();
    $this->installConfig(['mailsystem']);
    // Mail System ignores system.mail, so its own defaults must collect too.
    $this->config('mailsystem.settings')
      ->set('defaults', ['sender' => 'test_mail_collector', 'formatter' => 'php_mail'])
      ->set('modules', [
        'environment_guard_test' => ['order' => ['sender' => 'test_mail_collector', 'formatter' => 'php_mail']],
      ])
      ->save();
  }

  /**
   * Mail System is in charge, and the per-module entry is still guarded.
   */
  public function testPerModuleEntryIsGuarded(): void {
    $this->assertStringContainsString('Mailsystem', get_class($this->container->get('plugin.manager.mail')));
    $this->setPolicy('development', ['mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']]]);
    $this->container->get('plugin.manager.mail')->mail('environment_guard_test', 'order', 'jane@example.net', 'en');
    $mail = $this->getMails()[0];
    $this->assertSame('qa@example.test', $mail['to']);
    $this->assertSame('jane@example.net', $mail['headers']['X-Environment-Guard-Original-To']);
  }

  /**
   * Blocking works through Mail System too.
   */
  public function testBlock(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $result = $this->container->get('plugin.manager.mail')->mail('environment_guard_test', 'order', 'jane@example.net', 'en');
    $this->assertNull($result['result']);
    $this->assertSame([], $this->getMails());
  }

  /**
   * Production sends as addressed.
   */
  public function testProductionUntouched(): void {
    $this->setEnvironment('production', 'live');
    $this->container->get('plugin.manager.mail')->mail('environment_guard_test', 'order', 'jane@example.net', 'en');
    $mail = $this->getMails()[0];
    $this->assertSame('jane@example.net', $mail['to']);
    $this->assertArrayNotHasKey('X-Environment-Guard', $mail['headers']);
  }

}
