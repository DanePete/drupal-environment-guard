<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\Mail\MailInterface;
use Drupal\environment_guard\Mail\MailGuard;
use Drupal\Tests\environment_guard\Traits\OptionalModuleTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mime\Address;

/**
 * Regression test: a second Bcc key must not reach Symfony Mailer Lite.
 *
 * Started as a reproduction from the independent review; the assertions now
 * state the fixed behavior.
 */
#[CoversClass(MailGuard::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class SymfonyMailerLiteRegressionTest extends EnvironmentGuardKernelTestBase {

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
   * Two modules add Bcc in different letter case; neither copy survives.
   */
  public function testSecondBccKeyNeverReachesTransport(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@example.com']]]);
    $message = [
      'id' => 'acme_receipt',
      'module' => 'acme',
      'key' => 'receipt',
      'to' => 'ok@example.com',
      'from' => 'shop@example.test',
      'reply-to' => NULL,
      'langcode' => 'en',
      'params' => [],
      'send' => TRUE,
      'subject' => 'Receipt',
      'body' => ['Thanks'],
      'headers' => [
        'From' => 'shop@example.test',
        'Content-Type' => 'text/plain; charset=UTF-8; format=flowed; delsp=yes',
        'Bcc' => 'audit@example.net',
        'BCC' => 'hidden@example.net',
      ],
    ];
    // Exactly what MailManager::doMail() does: alter, then format and mail.
    $this->container->get('environment_guard.mail_guard')->alterMessage($message);
    $plugin = $this->container->get('plugin.manager.mail')->createInstance('symfony_mailer_lite');
    $this->assertInstanceOf(MailInterface::class, $plugin);
    $plugin->mail($plugin->format($message));

    $this->assertCount(1, $this->sent);
    $recipients = array_map(static fn (Address $a): string => $a->getAddress(), array_values($this->sent[0]->getEnvelope()->getRecipients()));
    $this->assertSame(['ok@example.com'], $recipients, 'Only the allowed recipient is on the envelope.');
  }

}
