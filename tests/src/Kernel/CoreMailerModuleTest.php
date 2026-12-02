<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\environment_guard\EventSubscriber\MailerMessageSubscriber;
use Drupal\environment_guard\Mail\MailGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Tests mail sent through core's experimental Mailer module.
 *
 * Where core ships the module (Drupal 12), code can send a Symfony Email
 * through the mailer service without the mail manager, so without
 * hook_mail_alter(). Its transports are built with Drupal's event
 * dispatcher, which is what lets the MessageEvent guard see that mail. The
 * kernel test base points the transport at "null", so nothing is delivered.
 */
#[CoversClass(MailGuard::class)]
#[CoversClass(MailerMessageSubscriber::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class CoreMailerModuleTest extends EnvironmentGuardKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'mailer', 'environment_guard', 'environment_guard_test'];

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
    // Runs before the kernel is booted: the root comes from core's own file.
    $root = dirname((string) (new \ReflectionClass(\Drupal::class))->getFileName(), 3);
    if (!is_dir($root . '/core/modules/mailer')) {
      static::markTestSkipped(sprintf('Drupal %s has no core Mailer module.', \Drupal::VERSION));
    }
    parent::setUp();
    // Core's originator subscriber stamps the site address on every message.
    $this->config('system.site')->set('mail', 'shop@example.test')->set('name', 'Acme')->save();
    $this->container->get('event_dispatcher')->addListener(SentMessageEvent::class, function (SentMessageEvent $event): void {
      $this->sent[] = $event->getMessage();
    });
  }

  /**
   * Sends an email to a customer through core's mailer service.
   */
  private function send(): void {
    $email = (new Email())
      ->from('shop@acme.example')
      ->to(new Address('jane@example.net', 'Jane Doe'))
      ->bcc('audit@example.net')
      ->subject('Your order at Acme')
      ->text('Thank you.');
    $this->container->get(MailerInterface::class)->send($email);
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
   * Mail through core's mailer service is rerouted or blocked.
   */
  public function testCoreMailerIsGuarded(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']]]);
    $this->send();
    $this->assertCount(1, $this->sent);
    $this->assertSame(['qa@example.test'], self::recipients($this->sent[0]));

    $this->sent = [];
    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $this->send();
    $this->assertSame([], $this->sent, 'A blocked message never reaches the transport.');

    $this->setEnvironment('production', 'live');
    $this->send();
    $this->assertCount(1, $this->sent);
    $this->assertSame(['jane@example.net', 'audit@example.net'], self::recipients($this->sent[0]), 'Production sends as addressed.');
  }

}
