<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Tests\environment_guard\Traits\OptionalModuleTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Tests the mail guard with Symfony Mailer Lite as the sender.
 *
 * Symfony Mailer Lite is a Mail plugin, so its mail passes hook_mail_alter();
 * its non-sendmail transports also dispatch Symfony Mailer's events, so the
 * second guard sees the message as well and must leave it alone. A null
 * transport stands in for SMTP.
 */
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class SymfonyMailerLiteIntegrationTest extends EnvironmentGuardKernelTestBase {

  use OptionalModuleTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'filter',
    'mailsystem',
    'symfony_mailer_lite',
    'environment_guard',
    'environment_guard_test',
  ];

  /**
   * What the transport was handed.
   *
   * @var list<\Symfony\Component\Mailer\SentMessage>
   */
  private array $sent = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    static::skipUnlessModulesUsable(['mailsystem', 'symfony_mailer_lite']);
    parent::setUp();
    $this->installConfig(['mailsystem', 'symfony_mailer_lite']);
    $this->config('system.site')->set('mail', 'shop@example.test')->save();
    // One failing transport (the shipped "native" one needs sendmail_path)
    // would replace them all, so only a null transport is left.
    $storage = $this->container->get('entity_type.manager')->getStorage('symfony_mailer_lite_transport');
    $storage->delete($storage->loadMultiple());
    $storage->create(['id' => 'null', 'label' => 'Null', 'plugin' => 'null', 'configuration' => []])->save();
    $this->config('symfony_mailer_lite.settings')->set('default_transport', 'null')->save();
    $this->config('mailsystem.settings')->set('defaults', [
      'sender' => 'symfony_mailer_lite',
      'formatter' => 'symfony_mailer_lite',
    ])->save();
    $this->container->get('event_dispatcher')->addListener(SentMessageEvent::class, function (SentMessageEvent $event): void {
      $this->sent[] = $event->getMessage();
    });
  }

  /**
   * Sends the test module's message.
   */
  private function send(): void {
    $this->container->get('plugin.manager.mail')->mail('environment_guard_test', 'order', 'Jane <jane@example.net>', 'en', ['cc' => 'boss@example.net']);
  }

  /**
   * The final envelope's recipients.
   *
   * @return list<string>
   *   Addresses.
   */
  private static function recipients(SentMessage $sent): array {
    return array_map(static fn (Address $a): string => $a->getAddress(), array_values($sent->getEnvelope()->getRecipients()));
  }

  /**
   * Rerouted once, in hook_mail_alter(), and left alone at the transport.
   */
  public function testReroute(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']]]);
    $this->send();
    $this->assertCount(1, $this->sent);
    $this->assertSame(['qa@example.test'], self::recipients($this->sent[0]));
    $message = $this->sent[0]->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $message);
    $this->assertSame('rerouted', $message->getHeaders()->get('X-Environment-Guard')?->getBodyAsString());
    $this->assertSame([], $message->getCc());
  }

  /**
   * A blocked message never reaches the transport.
   */
  public function testBlock(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $this->send();
    $this->assertSame([], $this->sent);
  }

  /**
   * Production sends as addressed.
   */
  public function testProductionUntouched(): void {
    $this->setEnvironment('production', 'live');
    $this->send();
    $this->assertCount(1, $this->sent);
    $this->assertSame(['jane@example.net', 'boss@example.net'], self::recipients($this->sent[0]));
  }

}
