<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Config;

/**
 * Finds credentials stored in configuration values.
 *
 * Two lists. "Live" formats carry an explicit production marker in the key
 * itself, so finding one outside production is a danger, not a guess. They
 * are searched for anywhere in a value (inside a URL, a JSON or YAML blob,
 * an "Authorization: Bearer" value or a multi-line textarea), because a
 * false alarm in a danger check is cheap and a miss is not. The "secret"
 * formats are well-known credential shapes that should not be in exported
 * configuration at all (use the Key module); finding one is a warning on
 * any environment, so most of them must fill the whole value.
 *
 * This scans configuration only. State, key-value stores and files are not
 * read.
 *
 * Results never contain any part of the value: the hint shown is the
 * documented public prefix of the format, taken from this class.
 */
final class CredentialScanner {

  /**
   * Formats that are live by definition: label, display prefix, pattern.
   *
   * @see https://docs.stripe.com/keys
   *
   * @var list<array{string, string, string}>
   */
  public const LIVE = [
    ['Stripe-style live secret key', 'sk_live_', '/(?<![0-9A-Za-z])sk_live_[0-9A-Za-z]{8,}/'],
    ['Stripe-style live restricted key', 'rk_live_', '/(?<![0-9A-Za-z])rk_live_[0-9A-Za-z]{8,}/'],
    ['Stripe-style live publishable key', 'pk_live_', '/(?<![0-9A-Za-z])pk_live_[0-9A-Za-z]{8,}/'],
    ['Braintree production access token', 'access_token$production$', '/access_token\$production\$/'],
    ['Razorpay live key', 'rzp_live_', '/(?<![0-9A-Za-z])rzp_live_[0-9A-Za-z]{8,}/'],
    ['Mollie live API key', 'live_', '/(?<![0-9A-Za-z_])live_[0-9A-Za-z]{25,}(?![0-9A-Za-z])/'],
  ];

  /**
   * Credential formats that do not belong in configuration.
   *
   * Order matters where formats share a prefix (Anthropic before OpenAI).
   *
   * @var list<array{string, string, string}>
   */
  public const SECRET = [
    ['Stripe-style test secret key', 'sk_test_', '/^(?:sk|rk)_test_[0-9A-Za-z]{8,}/'],
    ['Stripe-style webhook signing secret', 'whsec_', '/(?<![0-9A-Za-z])whsec_[0-9A-Za-z]{16,}/'],
    ['AWS access key ID', 'AKIA', '/^(?:AKIA|ASIA)[0-9A-Z]{16}$/'],
    ['SendGrid API key', 'SG.', '/^SG\.[A-Za-z0-9_-]{16,}\.[A-Za-z0-9_-]{16,}$/'],
    [
      'Slack webhook URL',
      'https://hooks.slack.com/services/',
      '#^https://hooks\.slack\.com/services/[A-Za-z0-9]+/[A-Za-z0-9]+/[A-Za-z0-9]+#',
    ],
    ['GitHub token', 'ghp_', '/^gh[pousr]_[A-Za-z0-9]{36,}$/'],
    ['Google API key', 'AIza', '/^AIza[0-9A-Za-z_-]{35}$/'],
    ['Mailchimp API key', '-us', '/^[0-9a-f]{32}-us[0-9]{1,2}$/'],
    ['Anthropic API key', 'sk-ant-', '/^sk-ant-[A-Za-z0-9_-]{20,}$/'],
    ['OpenAI API key', 'sk-', '/^sk-(?:proj-|svcacct-)?[A-Za-z0-9_-]{20,}$/'],
    [
      'Private key',
      '-----BEGIN PRIVATE KEY-----',
      '/-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED )?PRIVATE KEY-----/',
    ],
  ];

  /**
   * Longest value inspected; longer strings are only checked up to here.
   */
  private const MAX_LENGTH = 65536;

  /**
   * Finds live-format credentials.
   *
   * @param array<mixed> $data
   *   Configuration data.
   *
   * @return list<array{path: string, label: string, prefix: string}>
   *   Matches, with the dotted path of each value.
   */
  public static function findLive(array $data): array {
    return self::scan($data, self::LIVE);
  }

  /**
   * Finds other credential formats.
   *
   * @param array<mixed> $data
   *   Configuration data.
   *
   * @return list<array{path: string, label: string, prefix: string}>
   *   Matches, with the dotted path of each value.
   */
  public static function findSecrets(array $data): array {
    return self::scan($data, self::SECRET);
  }

  /**
   * Walks the data and matches every string against the patterns.
   *
   * @param array<mixed> $data
   *   The data.
   * @param list<array{string, string, string}> $patterns
   *   The patterns.
   * @param string $prefix
   *   The path so far.
   *
   * @return list<array{path: string, label: string, prefix: string}>
   *   Matches.
   */
  private static function scan(array $data, array $patterns, string $prefix = ''): array {
    $found = [];
    foreach ($data as $key => $value) {
      $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
      if (is_array($value)) {
        $found = array_merge($found, self::scan($value, $patterns, $path));
        continue;
      }
      if (!is_string($value) || strlen($value) < 8) {
        continue;
      }
      $value = substr(trim($value), 0, self::MAX_LENGTH);
      foreach ($patterns as [$label, $display, $pattern]) {
        if (preg_match($pattern, $value) === 1) {
          $found[] = ['path' => $path, 'label' => $label, 'prefix' => $display];
          break;
        }
      }
    }
    return $found;
  }

}
