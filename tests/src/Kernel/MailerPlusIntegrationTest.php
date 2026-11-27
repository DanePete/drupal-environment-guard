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
 * Tests the mail guard with Drupal Symfony Mailer Plus (symfony_mailer 2.x).
 *
 * Mailer Plus's native emails, and legacy mail for modules whose override is
 * enabled, never pass hook_mail_alter(); its transports are built with
 * Drupal's event dispatcher, so the MessageEvent guard covers them. Legacy
 * mail without an override passes both guards and must be changed once.
 */
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class MailerPlusIntegrationTest extends EnvironmentGuardKernelTestBase {

  use OptionalModuleTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'filter',
    'symfony_mailer',
    'mailer_transport',
    'mailer_policy',
    'mailer_override',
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
    static::skipUnlessModulesUsable(['symfony_mailer', 'mailer_transport', 'mailer_policy', 'mailer_override']);
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['filter', 'symfony_mailer', 'mailer_transport', 'mailer_policy', 'mailer_override']);
    $this->config('system.site')->set('mail', 'shop@example.test')->save();
    // The shipped default is sendmail; a null transport delivers nothing.
    $this->container->get('entity_type.manager')->getStorage('mailer_transport')
      ->create(['id' => 'null', 'label' => 'Null', 'plugin' => 'null', 'configuration' => []])
      ->save();
    $this->config('mailer_transport.settings')->set('default_transport', 'null')->save();
    $this->container->get('event_dispatcher')->addListener(SentMessageEvent::class, function (SentMessageEvent $event): void {
      $this->sent[] = $event->getMessage();
    });
  }

  /**
   * Sends a native Mailer Plus email to the customer.
   */
  private function sendNative(): void {
    $mailer = $this->container->get('Drupal\symfony_mailer\MailerPlusInterface');
    $email = static::callOptional($mailer, 'newEmail', 'environment_guard_test.order');
    $this->assertIsObject($email);
    $email = static::callOptional($email, 'setTo', 'jane@example.net');
    $this->assertIsObject($email);
    $email = static::callOptional($email, 'addCallback', static function ($email): void {
      static::callOptional(static::callOptional($email, 'setSubject', 'Your order at Acme'), 'setBody', ['#markup' => 'Thank you.']);
    });
    $this->assertIsObject($email);
    static::callOptional($email, 'send');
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
   * A native email is rerouted at the transport.
   */
  public function testNativeReroute(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']]]);
    $this->sendNative();
    $this->assertCount(1, $this->sent);
    $this->assertSame(['qa@example.test'], self::recipients($this->sent[0]));
    $message = $this->sent[0]->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $message);
    $this->assertSame('qa@example.test', $message->getTo()[0]->getAddress());
    $this->assertSame('jane@example.net', $message->getHeaders()->get('X-Environment-Guard-Original-To')?->getBodyAsString());
  }

  /**
   * A blocked native email never reaches the transport.
   */
  public function testNativeBlock(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $this->sendNative();
    $this->assertSame([], $this->sent);
  }

  /**
   * Legacy mail is changed once, in hook_mail_alter().
   */
  public function testLegacyReroute(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']]]);
    $this->container->get('plugin.manager.mail')->mail('environment_guard_test', 'order', 'jane@example.net', 'en');
    $this->assertCount(1, $this->sent);
    $this->assertSame(['qa@example.test'], self::recipients($this->sent[0]));
    $message = $this->sent[0]->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $message);
    // Mailer Plus lower-cases legacy header names.
    $this->assertSame('rerouted', $message->getHeaders()->get('x-environment-guard')?->getBodyAsString());
  }

  /**
   * Production sends as addressed.
   */
  public function testProductionUntouched(): void {
    $this->setEnvironment('production', 'live');
    $this->sendNative();
    $this->assertCount(1, $this->sent);
    $this->assertSame(['jane@example.net'], self::recipients($this->sent[0]));
  }

}
