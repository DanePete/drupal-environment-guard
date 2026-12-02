<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\environment_guard\Mail\AddressList;
use Drupal\environment_guard\Mail\MailDecision;
use Drupal\environment_guard\Mail\MailGuard;
use Drupal\environment_guard\Policy\MailMode;
use Drupal\environment_guard\Policy\MailPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests address parsing and the pure mail decision.
 */
#[CoversClass(AddressList::class)]
#[CoversClass(MailGuard::class)]
#[CoversClass(MailPolicy::class)]
#[Group('environment_guard')]
final class MailDecisionTest extends UnitTestCase {

  /**
   * Address lists split only at top-level separators.
   *
   * @param string $value
   *   The header value.
   * @param list<string> $expected
   *   The entries.
   */
  #[DataProvider('providerSplit')]
  public function testSplit(string $value, array $expected): void {
    $this->assertSame($expected, AddressList::split($value));
  }

  /**
   * Data for testSplit().
   *
   * @return array<string, array{string, list<string>}>
   *   Cases.
   */
  public static function providerSplit(): array {
    return [
      'single' => ['jane@example.com', ['jane@example.com']],
      'two' => ['jane@example.com, joe@example.com', ['jane@example.com', 'joe@example.com']],
      'semicolon' => ['jane@example.com;joe@example.com', ['jane@example.com', 'joe@example.com']],
      'display names' => [
        'Jane <jane@example.com>, Joe <joe@example.com>',
        ['Jane <jane@example.com>', 'Joe <joe@example.com>'],
      ],
      'comma in quotes' => [
        '"Doe, Jane" <jane@example.com>, joe@example.com',
        ['"Doe, Jane" <jane@example.com>', 'joe@example.com'],
      ],
      'escaped quote' => ['"Jane \\"JJ\\", Doe" <jane@example.com>', ['"Jane \\"JJ\\", Doe" <jane@example.com>']],
      'comma in comment' => [
        'jane@example.com (Sales, North), joe@example.com',
        ['jane@example.com (Sales, North)', 'joe@example.com'],
      ],
      'empty entries dropped' => [' , jane@example.com,, ', ['jane@example.com']],
      'empty' => ['', []],
    ];
  }

  /**
   * Entries reduce to their address, or NULL when invalid.
   */
  public function testAddress(): void {
    $this->assertSame('jane@example.com', AddressList::address('Jane <jane@example.com>'));
    $this->assertSame('jane@example.com', AddressList::address('"Doe, Jane" <jane@example.com>'));
    $this->assertNull(AddressList::address('not an address'));
    $this->assertNull(AddressList::address(''));
    $this->assertSame('a@example.com', AddressList::address("a@example.com\r\n"), 'Line breaks are removed first.');
  }

  /**
   * Allow sends everything as addressed.
   */
  public function testAllow(): void {
    $decision = MailGuard::decide(new MailPolicy(MailMode::Allow), ['customer@example.net']);
    $this->assertSame(MailDecision::UNCHANGED, $decision->action);
  }

  /**
   * Reroute replaces disallowed recipients and keeps allowed ones in place.
   */
  public function testReroute(): void {
    $policy = new MailPolicy(MailMode::Reroute, ['qa@example.test', 'QA@example.test', 'dev@example.test'], ['*@acme.example']);
    $decision = MailGuard::decide($policy, ['Customer <customer@example.net>', 'Staff <staff@acme.example>'], ['other@example.net'], [
      'boss@acme.example',
      'spy@example.org',
    ]);
    $this->assertSame(MailDecision::REROUTED, $decision->action);
    $this->assertSame(['Staff <staff@acme.example>', 'qa@example.test', 'dev@example.test'], $decision->to, 'Reroute targets are added once each, case-insensitively.');
    $this->assertSame([], $decision->cc);
    $this->assertSame(['boss@acme.example'], $decision->bcc);
    $this->assertSame(3, $decision->removed);
  }

  /**
   * A message already addressed to allowed recipients is left alone.
   */
  public function testAllAllowed(): void {
    $policy = new MailPolicy(MailMode::Reroute, ['qa@example.test'], ['*@acme.example']);
    $decision = MailGuard::decide($policy, ['STAFF@ACME.EXAMPLE'], ['qa@example.test']);
    $this->assertSame(MailDecision::UNCHANGED, $decision->action, 'Matching is case-insensitive and reroute targets count as allowed.');
    $this->assertSame(0, $decision->removed);
  }

  /**
   * Block trims to allowed recipients, or blocks entirely.
   */
  public function testBlock(): void {
    $policy = new MailPolicy(MailMode::Block, [], ['*@acme.example']);
    $trimmed = MailGuard::decide($policy, ['staff@acme.example', 'customer@example.net'], ['cc@example.net']);
    $this->assertSame(MailDecision::TRIMMED, $trimmed->action);
    $this->assertSame(['staff@acme.example'], $trimmed->to);
    $this->assertSame(2, $trimmed->removed);

    $blocked = MailGuard::decide($policy, ['customer@example.net']);
    $this->assertSame(MailDecision::BLOCKED, $blocked->action);
    $this->assertSame([], $blocked->recipients());

    // An allowed Bcc is never promoted into To, which would expose it.
    $bcc_only = MailGuard::decide($policy, ['customer@example.net'], [], ['staff@acme.example']);
    $this->assertSame(MailDecision::BLOCKED, $bcc_only->action);
  }

  /**
   * Reroute without an address blocks instead of losing mail silently.
   */
  public function testRerouteWithoutAddressBlocks(): void {
    $policy = new MailPolicy(MailMode::Reroute);
    $this->assertTrue($policy->isMisconfigured());
    $this->assertSame(MailMode::Block, $policy->effectiveMode());
    $this->assertSame(MailDecision::BLOCKED, MailGuard::decide($policy, ['customer@example.net'])->action);
  }

  /**
   * Invalid entries are never delivered to.
   */
  public function testInvalidRecipients(): void {
    $policy = new MailPolicy(MailMode::Reroute, ['qa@example.test'], ['*']);
    $decision = MailGuard::decide($policy, ['not an address', 'customer@example.net']);
    $this->assertSame(MailDecision::REROUTED, $decision->action, 'Even "*" does not let an invalid entry through.');
    $this->assertSame(['customer@example.net', 'qa@example.test'], $decision->to);
    $this->assertSame(1, $decision->removed);
  }

  /**
   * In block mode, a value the guard cannot read blocks the whole message.
   *
   * Whatever the guard cannot parse, a sender might still deliver to.
   */
  public function testUnreadableRecipientsBlock(): void {
    $policy = new MailPolicy(MailMode::Block, [], ['*@acme.example']);
    $this->assertSame(MailDecision::BLOCKED, MailGuard::decide($policy, ['staff@acme.example', 'not an address'])->action);
    $this->assertSame(MailDecision::BLOCKED, MailGuard::decide($policy, ['staff@acme.example'], [], [], FALSE)->action, 'An unreadable header value.');
    $this->assertSame(MailDecision::TRIMMED, MailGuard::decide($policy, ['staff@acme.example', 'customer@example.net'])->action);

    // Reroute sends to the reroute addresses only, so nothing unread goes out.
    $reroute = new MailPolicy(MailMode::Reroute, ['qa@example.test']);
    $decision = MailGuard::decide($reroute, ['staff@acme.example'], [], [], FALSE);
    $this->assertSame(MailDecision::REROUTED, $decision->action);
    $this->assertSame(['qa@example.test'], $decision->to);
  }

  /**
   * An entry that carries a second address cannot be read as one recipient.
   *
   * Senders split address lists in their own ways: core's php_mail and
   * symfony_mailer plugins cut at every comma that is not inside a quoted
   * field, others at every comma. Text the guard takes for a display name,
   * a comment or a leftover after the address is a recipient to them.
   */
  public function testEntryHidingAnotherAddress(): void {
    $hiding = [
      'unclosed quote' => 'Staff <staff@acme.example> "x, customer@example.net',
      'unclosed quote in the name' => 'Jo "Staff <staff@acme.example>, customer@example.net',
      'unclosed comment' => 'Staff <staff@acme.example> (x, customer@example.net',
      'unclosed comment in the name' => 'Team (EU <staff@acme.example>, customer@example.net',
      'quoted name' => '"x, customer@example.net, y" <staff@acme.example>',
      'after the address' => 'Staff <staff@acme.example> customer@example.net',
      'before the address' => 'customer@example.net <staff@acme.example>',
      'joined to the address' => 'xstaff@acme.example <staff@acme.example>',
      // Symfony's address parser, which core's senders use, takes
      // "customer @ example.net" for an address as well.
      'spaced out' => 'Staff <staff@acme.example> "x, customer @ example.net',
      'a stray at sign' => '"Sales @ Acme" <staff@acme.example>',
    ];
    $block = new MailPolicy(MailMode::Block, [], ['*@acme.example']);
    $reroute = new MailPolicy(MailMode::Reroute, ['qa@example.test'], ['*@acme.example']);
    foreach ($hiding as $label => $value) {
      foreach (AddressList::split($value) as $entry) {
        if (str_contains($entry, 'staff@acme.example')) {
          $this->assertNull(AddressList::address($entry), $label);
        }
      }
      $entries = AddressList::split($value);
      $this->assertSame(MailDecision::BLOCKED, MailGuard::decide($block, ['staff@acme.example'], $entries)->action, $label);
      $decision = MailGuard::decide($reroute, ['staff@acme.example'], $entries);
      $this->assertSame(MailDecision::REROUTED, $decision->action, $label);
      $this->assertSame([], $decision->cc, $label);
    }

    // A display name that repeats the address itself hides nothing.
    $this->assertSame('jane@acme.example', AddressList::address('"jane@acme.example" <jane@acme.example>'));
    $this->assertSame('jane@acme.example', AddressList::address("'Jane@Acme.Example' <jane@acme.example>"));
    $decision = MailGuard::decide($block, ['"jane@acme.example" <jane@acme.example>'], ['"Doe, Jane (Sales)" <jane@acme.example>']);
    $this->assertSame(MailDecision::UNCHANGED, $decision->action);
  }

  /**
   * Reroute addresses are not an allowed list once mail is blocked.
   *
   * The settings form hides the reroute addresses in block mode but keeps
   * them stored, and "block" promises that nothing is sent beyond the
   * always-deliver list.
   */
  public function testBlockIgnoresRerouteAddresses(): void {
    $policy = new MailPolicy(MailMode::Block, ['qa@example.test'], ['*@acme.example']);
    $this->assertSame(MailDecision::BLOCKED, MailGuard::decide($policy, ['qa@example.test'])->action);
    $trimmed = MailGuard::decide($policy, ['staff@acme.example', 'qa@example.test']);
    $this->assertSame(MailDecision::TRIMMED, $trimmed->action);
    $this->assertSame(['staff@acme.example'], $trimmed->to);
    $this->assertFalse($policy->allowedRecipients->matches('qa@example.test'));

    // In reroute mode they are allowed, which keeps decisions idempotent.
    $reroute = new MailPolicy(MailMode::Reroute, ['qa@example.test'], ['*@acme.example']);
    $this->assertTrue($reroute->allowedRecipients->matches('qa@example.test'));
    $this->assertSame(MailDecision::UNCHANGED, MailGuard::decide($reroute, ['qa@example.test'])->action);
  }

  /**
   * No recipients at all is nothing to change.
   */
  public function testNoRecipients(): void {
    $this->assertSame(MailDecision::UNCHANGED, MailGuard::decide(new MailPolicy(MailMode::Block), [])->action);
  }

}
