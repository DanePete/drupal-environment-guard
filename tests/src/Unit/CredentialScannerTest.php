<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\environment_guard\Config\CredentialScanner;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

// cspell:ignore sendgrid MIIE MIIB
/**
 * Tests credential detection in configuration values.
 *
 * Every value here is made up and only shaped like the real format.
 */
#[CoversClass(CredentialScanner::class)]
#[Group('environment_guard')]
final class CredentialScannerTest extends UnitTestCase {

  /**
   * Live formats.
   */
  #[DataProvider('providerLive')]
  public function testLive(string $value, ?string $label): void {
    $found = CredentialScanner::findLive(['key' => $value]);
    if ($label === NULL) {
      $this->assertSame([], $found);
      return;
    }
    $this->assertCount(1, $found);
    $this->assertSame($label, $found[0]['label']);
    $this->assertSame('key', $found[0]['path']);
    $this->assertStringNotContainsString(substr($value, -6), $found[0]['prefix'], 'The hint never contains the secret part.');
  }

  /**
   * Data for testLive().
   *
   * @return array<string, array{string, string|null}>
   *   Cases.
   */
  public static function providerLive(): array {
    return [
      'stripe secret' => ['sk_live_' . str_repeat('A1b2', 6), 'Stripe-style live secret key'],
      'stripe restricted' => ['rk_live_' . str_repeat('Z9y8', 6), 'Stripe-style live restricted key'],
      'stripe publishable' => ['pk_live_' . str_repeat('Q4w5', 6), 'Stripe-style live publishable key'],
      'braintree' => ['access_token$production$abc123$' . str_repeat('f', 32), 'Braintree production access token'],
      'razorpay' => ['rzp_live_' . str_repeat('K', 14), 'Razorpay live key'],
      'mollie' => ['live_' . str_repeat('m', 30), 'Mollie live API key'],
      'stripe test is not live' => ['sk_test_' . str_repeat('A1b2', 6), NULL],
      'too short' => ['sk_live_', NULL],
      'live word in text' => ['We go live_ next week with the new site', NULL],
      'plain text' => ['hello world', NULL],
      'inside a url' => [
        'https://api.example.test/v1/charge?key=sk_live_' . str_repeat('C3d4', 6) . '&x=1',
        'Stripe-style live secret key',
      ],
      'inside json' => ['{"secret": "rk_live_' . str_repeat('E5f6', 6) . '"}', 'Stripe-style live restricted key'],
      'bearer header' => ['Authorization: Bearer sk_live_' . str_repeat('G7h8', 6), 'Stripe-style live secret key'],
      'second line of a textarea' => ["first line\nmollie: live_" . str_repeat('n', 30) . "\n", 'Mollie live API key'],
      'part of a longer word' => ['xsk_live_' . str_repeat('J', 20), NULL],
    ];
  }

  /**
   * Other credential formats.
   */
  #[DataProvider('providerSecret')]
  public function testSecret(string $value, ?string $label): void {
    $found = CredentialScanner::findSecrets(['a' => ['b' => [$value]]]);
    if ($label === NULL) {
      $this->assertSame([], $found);
      return;
    }
    $this->assertCount(1, $found);
    $this->assertSame($label, $found[0]['label']);
    $this->assertSame('a.b.0', $found[0]['path'], 'Nested paths are reported with dots.');
  }

  /**
   * Data for testSecret().
   *
   * @return array<string, array{string, string|null}>
   *   Cases.
   */
  public static function providerSecret(): array {
    return [
      'stripe test' => ['sk_test_' . str_repeat('A1b2', 6), 'Stripe-style test secret key'],
      'aws' => ['AKIA' . str_repeat('ABCD', 4), 'AWS access key ID'],
      'sendgrid' => ['SG.' . str_repeat('a', 22) . '.' . str_repeat('b', 43), 'SendGrid API key'],
      'slack' => ['https://hooks.slack.com/services/T000/B000/XXXXXXXX', 'Slack webhook URL'],
      'github' => ['ghp_' . str_repeat('x', 36), 'GitHub token'],
      'google' => ['AIza' . str_repeat('y', 35), 'Google API key'],
      'mailchimp' => [str_repeat('0a', 16) . '-us21', 'Mailchimp API key'],
      'anthropic before openai' => ['sk-ant-' . str_repeat('z', 30), 'Anthropic API key'],
      'openai' => ['sk-proj-' . str_repeat('z', 30), 'OpenAI API key'],
      'private key' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIE...", 'Private key'],
      'stripe webhook secret' => ['whsec_' . str_repeat('w', 32), 'Stripe-style webhook signing secret'],
      'public key is fine' => ["-----BEGIN PUBLIC KEY-----\nMIIB...", NULL],
      'uuid is fine' => ['3f2504e0-4f89-11d3-9a0c-0305e82c3301', NULL],
      'url is fine' => ['https://api.example.com/v1', NULL],
    ];
  }

  /**
   * Non-strings and huge values are handled.
   */
  public function testShapes(): void {
    $data = [
      'number' => 12345678,
      'bool' => TRUE,
      'null' => NULL,
      'huge' => 'sk_live_' . str_repeat('a', 100000),
      'list' => ['x', ['sk_live_' . str_repeat('b', 24)]],
    ];
    $found = CredentialScanner::findLive($data);
    $this->assertSame(['huge', 'list.1.0'], array_column($found, 'path'));
    $this->assertSame([], CredentialScanner::findLive([]));
  }

}
