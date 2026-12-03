<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\environment_guard\EventSubscriber\MailerMessageSubscriber;
use Drupal\environment_guard\Mail\GuardedEnvelope;
use Drupal\environment_guard\Mail\MailGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Tests mail sent through a Symfony Mailer transport with Drupal's dispatcher.
 *
 * This is how symfony_mailer 2.x and symfony_mailer_lite build transports;
 * a NullTransport stands in for SMTP, so nothing is delivered.
 */
#[CoversClass(MailGuard::class)]
#[CoversClass(MailerMessageSubscriber::class)]
#[CoversClass(GuardedEnvelope::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class MailerMessageEventTest extends EnvironmentGuardKernelTestBase {

  /**
   * Sends a message through a transport wired to Drupal's dispatcher.
   */
  private function send(RawMessage $message, ?Envelope $envelope = NULL): ?SentMessage {
    return (new NullTransport($this->container->get('event_dispatcher')))->send($message, $envelope);
  }

  /**
   * A message to the customer.
   */
  private function email(): Email {
    return (new Email())
      ->from('shop@acme.example')
      ->to(new Address('jane@example.net', 'Jane Doe'))
      ->cc('boss@example.net')
      ->bcc('audit@example.net')
      ->subject('Your order at Acme')
      ->text('Thank you.');
  }

  /**
   * Rerouting changes both the headers and the envelope.
   */
  public function testReroute(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test'], 'subject_prefix' => '[dev] '],
    ]);
    $sent = $this->send($this->email());
    $this->assertNotNull($sent);
    $this->assertSame(['qa@example.test'], array_map(static fn (Address $a): string => $a->getAddress(), $sent->getEnvelope()->getRecipients()));
    $message = $sent->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $message);
    $this->assertSame('qa@example.test', $message->getTo()[0]->getAddress());
    $this->assertSame([], $message->getCc());
    $this->assertFalse($message->getHeaders()->has('Cc'), 'No empty Cc header is left behind.');
    $this->assertSame('[dev] Your order at Acme', $message->getSubject());
    $headers = $message->getHeaders();
    $this->assertSame('rerouted', $headers->get('X-Environment-Guard')?->getBodyAsString());
    $this->assertSame('"Jane Doe" <jane@example.net>', $headers->get('X-Environment-Guard-Original-To')?->getBodyAsString());
    $this->assertSame('audit@example.net', $headers->get('X-Environment-Guard-Original-Bcc')?->getBodyAsString());
  }

  /**
   * Blocking rejects the message, so the transport sends nothing.
   */
  public function testBlock(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $this->assertNull($this->send($this->email()));
  }

  /**
   * A recipient only on the envelope is judged too.
   */
  public function testEnvelopeOnlyRecipient(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@acme.example']]]);
    $email = (new Email())->from('shop@acme.example')->to('staff@acme.example')->subject('Hi')->text('x');
    $envelope = new Envelope(new Address('shop@acme.example'), [
      new Address('staff@acme.example'),
      new Address('hidden@example.net'),
    ]);
    $sent = $this->send($email, $envelope);
    $this->assertNotNull($sent);
    $this->assertSame(['staff@acme.example'], array_map(static fn (Address $a): string => $a->getAddress(), $sent->getEnvelope()->getRecipients()));
  }

  /**
   * A raw message has only its envelope to go on.
   */
  public function testRawMessage(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']]]);
    $envelope = new Envelope(new Address('shop@acme.example'), [new Address('jane@example.net')]);
    $sent = $this->send(new RawMessage("Subject: hi\r\n\r\nbody"), $envelope);
    $this->assertNotNull($sent);
    $this->assertSame('qa@example.test', $sent->getEnvelope()->getRecipients()[0]->getAddress());

    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $this->assertNull($this->send(new RawMessage('x'), $envelope));
  }

  /**
   * A guarded message passes again unchanged; the marker exempts nothing.
   *
   * Mail rerouted on the hook path reaches the transport with the marker,
   * and is judged again: its recipients are now allowed, so nothing
   * changes, and the subject is not prefixed twice.
   */
  public function testIdempotent(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test'], 'subject_prefix' => '[dev] '],
    ]);
    $first = $this->send($this->email());
    $this->assertNotNull($first);
    $message = $first->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $message);
    $second = $this->send($message);
    $this->assertNotNull($second);
    $again = $second->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $again);
    $this->assertSame('[dev] Your order at Acme', $again->getSubject());
    $this->assertSame(['qa@example.test'], array_map(static fn (Address $a): string => $a->getAddress(), $second->getEnvelope()->getRecipients()));
    $this->assertSame('"Jane Doe" <jane@example.net>', $again->getHeaders()->get('X-Environment-Guard-Original-To')?->getBodyAsString(), 'The first record of the originals is kept.');

    // Someone else's marker does not get a message past the policy.
    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $email = $this->email();
    $email->getHeaders()->addTextHeader('X-Environment-Guard', 'rerouted');
    $this->assertNull($this->send($email));
  }

  /**
   * A record of the Bcc list never goes to a recipient added later.
   *
   * The first pass records the Bcc list because only the reroute address
   * receives the message. A listener that then copies in an address the
   * policy allows, such as a staff archive, would show it who was copied
   * in secret.
   */
  public function testBccRecordIsDroppedForLaterRecipients(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test'], 'allowed_recipients' => ['*@example.com']],
    ]);
    $first = $this->send($this->email());
    $this->assertNotNull($first);
    $message = $first->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $message);
    $this->assertSame('audit@example.net', $message->getHeaders()->get('X-Environment-Guard-Original-Bcc')?->getBodyAsString(), 'Only the reroute address sees the record.');

    $message->cc('archive@example.com');
    $second = $this->send($message);
    $this->assertNotNull($second);
    $again = $second->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $again);
    $this->assertSame(['qa@example.test', 'archive@example.com'], array_map(static fn (Address $a): string => $a->getAddress(), $second->getEnvelope()->getRecipients()));
    $this->assertFalse($again->getHeaders()->has('X-Environment-Guard-Original-Bcc'), 'The archive address does not see the Bcc list.');
    $this->assertSame('"Jane Doe" <jane@example.net>', $again->getHeaders()->get('X-Environment-Guard-Original-To')?->getBodyAsString(), 'The rest of the record is kept.');
  }

  /**
   * An API transport still tells To apart from Cc and Bcc.
   *
   * Symfony's API transports (Mailgun, SendGrid, Postmark and others) send
   * as "to" every envelope recipient that is not one of the message's own
   * Cc or Bcc Address objects, compared by identity. An Envelope copies the
   * addresses it is given, so replacing a message's own envelope with a new
   * one put every Cc and Bcc recipient into "to" as well, showing the Bcc
   * recipient to everyone.
   */
  public function testApiTransportKeepsCcAndBccApart(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@acme.example']]]);
    $email = (new Email())
      ->from('shop@acme.example')
      ->to('staff@acme.example', 'jane@example.net')
      ->cc('boss@acme.example')
      ->bcc('audit@acme.example')
      ->subject('Order 1001')
      ->text('x');
    $sent = $this->send($email);
    $this->assertNotNull($sent);
    $message = $sent->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $message);
    $addresses = static fn (array $list): array => array_values(array_map(static fn (Address $a): string => $a->getAddress(), $list));
    $this->assertSame(['staff@acme.example', 'boss@acme.example', 'audit@acme.example'], $addresses($sent->getEnvelope()->getRecipients()));

    // What an API transport sends as "to", computed by Symfony's own code.
    $api = new class() extends AbstractApiTransport {

      /**
       * Builds the stand-in without an HTTP client; it never sends.
       */
      public function __construct() {}

      /**
       * {@inheritdoc}
       */
      public function __toString(): string {
        return 'api://stand-in';
      }

      /**
       * {@inheritdoc}
       */
      protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): never {
        throw new \LogicException('Nothing is sent.');
      }

      /**
       * The recipients the transport would put in "to".
       *
       * @return list<\Symfony\Component\Mime\Address>
       *   The addresses.
       */
      public function to(Email $email, Envelope $envelope): array {
        return array_values($this->getRecipients($email, $envelope));
      }

    };
    $this->assertSame(['staff@acme.example'], $addresses($api->to($message, $sent->getEnvelope())), 'Cc and Bcc recipients are not sent as To.');

    // The guarded envelope stays as decided when the headers change later.
    $message->addBcc('late@example.net');
    $this->assertSame(['staff@acme.example', 'boss@acme.example', 'audit@acme.example'], $addresses($sent->getEnvelope()->getRecipients()));
  }

  /**
   * Production sends as addressed.
   */
  public function testProductionUntouched(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $this->setEnvironment('production', 'live');
    $sent = $this->send($this->email());
    $this->assertNotNull($sent);
    $this->assertCount(3, $sent->getEnvelope()->getRecipients());
    $message = $sent->getOriginalMessage();
    $this->assertInstanceOf(Email::class, $message);
    $this->assertFalse($message->getHeaders()->has('X-Environment-Guard'));
  }

}
