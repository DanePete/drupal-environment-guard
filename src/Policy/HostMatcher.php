<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * Matches outbound hosts against host patterns.
 *
 * Pattern forms:
 * - "api.example.com": that host only.
 * - "*.example.com": any subdomain of example.com, not example.com itself.
 * - ".example.com": example.com and every subdomain.
 * - "*": every host.
 * - "192.0.2.10" or "2001:db8::1": that IP literal.
 * - "10.0.0.0/8" or "fd00::/8": IP literals inside the block.
 *
 * Matching is on the URL's host as written. DNS is never resolved: this is a
 * policy about which systems the site may talk to, not an SSRF filter, and a
 * lookup per outbound call would cost more than the call is worth.
 */
final class HostMatcher {

  /**
   * Exact host names and IP literals, as keys.
   *
   * @var array<string, true>
   */
  private array $exact = [];

  /**
   * Suffixes that match subdomains only (from "*.example.com").
   *
   * @var list<string>
   */
  private array $subdomainSuffixes = [];

  /**
   * Domains that match themselves and subdomains (from ".example.com").
   *
   * @var list<string>
   */
  private array $domains = [];

  /**
   * CIDR blocks as [packed network, prefix length].
   *
   * @var list<array{string, int}>
   */
  private array $blocks = [];

  /**
   * Whether "*" was given.
   */
  private bool $all = FALSE;

  /**
   * Patterns that were given and cannot be used.
   *
   * @var list<string>
   */
  private array $unusable = [];

  /**
   * Constructs a HostMatcher.
   *
   * @param array<mixed> $patterns
   *   Host patterns. Invalid ones match nothing and are kept for
   *   self::unusable(); validate them on input with self::isValidPattern().
   */
  public function __construct(array $patterns) {
    foreach ($patterns as $pattern) {
      if (!is_string($pattern) || trim($pattern) === '') {
        continue;
      }
      if (!self::isValidPattern($pattern)) {
        $this->unusable[] = trim($pattern);
        continue;
      }
      $pattern = strtolower(trim($pattern));
      if ($pattern === '*') {
        $this->all = TRUE;
      }
      elseif (str_contains($pattern, '/')) {
        [$ip, $prefix] = explode('/', $pattern, 2);
        $this->blocks[] = [(string) inet_pton($ip), (int) $prefix];
      }
      elseif (str_starts_with($pattern, '*.')) {
        $this->subdomainSuffixes[] = '.' . self::normalizeHost(substr($pattern, 2));
      }
      elseif (str_starts_with($pattern, '.')) {
        $this->domains[] = self::normalizeHost(substr($pattern, 1));
      }
      else {
        $this->exact[self::normalizeHost($pattern)] = TRUE;
      }
    }
  }

  /**
   * Whether a host matches.
   *
   * @param string $host
   *   A URL host, for example from \Psr\Http\Message\UriInterface::getHost().
   */
  public function matches(string $host): bool {
    if ($this->all) {
      return TRUE;
    }
    $host = self::normalizeHost($host);
    if ($host === '') {
      return FALSE;
    }
    if (isset($this->exact[$host])) {
      return TRUE;
    }
    foreach ($this->subdomainSuffixes as $suffix) {
      if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
        return TRUE;
      }
    }
    foreach ($this->domains as $domain) {
      if ($host === $domain || str_ends_with($host, '.' . $domain)) {
        return TRUE;
      }
    }
    if ($this->blocks && filter_var($host, FILTER_VALIDATE_IP)) {
      $packed = (string) inet_pton($host);
      foreach ($this->blocks as [$network, $prefix]) {
        if (strlen($packed) === strlen($network) && self::inBlock($packed, $network, $prefix)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Whether no pattern was given.
   */
  public function isEmpty(): bool {
    return !$this->all && !$this->exact && !$this->subdomainSuffixes && !$this->domains && !$this->blocks;
  }

  /**
   * The patterns that were given and match nothing because they are invalid.
   *
   * The settings form refuses these, but settings.php, an edited export or
   * drush config:set can put one in: a URL, or a host with a port or a path.
   * In a list of refused hosts that is a host left open, so the check has to
   * be able to name it.
   *
   * @return list<string>
   *   The patterns, trimmed.
   */
  public function unusable(): array {
    return $this->unusable;
  }

  /**
   * Validates one host pattern.
   */
  public static function isValidPattern(string $pattern): bool {
    $pattern = strtolower(trim($pattern));
    if ($pattern === '*') {
      return TRUE;
    }
    if (str_contains($pattern, '/')) {
      [$ip, $prefix] = explode('/', $pattern, 2);
      if (!filter_var($ip, FILTER_VALIDATE_IP) || !ctype_digit($prefix)) {
        return FALSE;
      }
      $max = str_contains($ip, ':') ? 128 : 32;
      return (int) $prefix <= $max;
    }
    if (filter_var(trim($pattern, '[]'), FILTER_VALIDATE_IP)) {
      return TRUE;
    }
    if (str_starts_with($pattern, '*.')) {
      $pattern = substr($pattern, 2);
    }
    elseif (str_starts_with($pattern, '.')) {
      $pattern = substr($pattern, 1);
    }
    return self::isValidHostname(self::normalizeHost($pattern));
  }

  /**
   * Normalizes a host for comparison.
   *
   * Lower case, no brackets or trailing dot, internationalized names as
   * ASCII, IP addresses in their canonical form. HTTP clients (cURL among
   * them) also connect to the old numeric IPv4 spellings ("2130706433",
   * "0x7f000001", "0177.0.0.1", "127.1") and to IPv4-mapped IPv6 addresses
   * ("::ffff:127.0.0.1"), so those become the dotted address they reach,
   * without any DNS lookup. cURL also percent-decodes a host before it
   * connects ("127%2E0%2E0%2E1" is 127.0.0.1), so the host is decoded
   * once first, as cURL does; recent Guzzle refuses such hosts, older
   * versions pass them on.
   */
  public static function normalizeHost(string $host): string {
    $host = strtolower(trim(rawurldecode($host)));
    if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
      $host = substr($host, 1, -1);
    }
    $host = rtrim($host, '.');
    if (($ipv4 = self::numericIpv4($host)) !== NULL) {
      return $ipv4;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
      // One spelling per address: "2001:DB8:0::1" and "2001:db8::1" are equal.
      $packed = inet_pton($host);
      if ($packed === FALSE) {
        return $host;
      }
      if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
        return (string) inet_ntop(substr($packed, 12));
      }
      return (string) inet_ntop($packed);
    }
    if ($host !== '' && preg_match('/[^\x20-\x7e]/', $host) === 1 && function_exists('idn_to_ascii')) {
      // Non-transitional, as cURL (libidn2) and Guzzle convert names: a
      // German sharp s stays itself instead of becoming "ss", which names a
      // different domain. ICU before 76 and the intl polyfill otherwise
      // apply the transitional rules.
      $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
      if (is_string($ascii)) {
        $host = $ascii;
      }
    }
    return $host;
  }

  /**
   * Reads a numeric IPv4 host the way inet_aton() and cURL do.
   *
   * One to four parts, each decimal, octal (leading 0) or hexadecimal
   * (leading 0x); the last part fills the bytes that remain.
   *
   * @return string|null
   *   The dotted address, or NULL when the host is not numeric.
   */
  private static function numericIpv4(string $host): ?string {
    if ($host === '' || preg_match('/^[0-9a-fx.]+$/', $host) !== 1) {
      return NULL;
    }
    $parts = explode('.', $host);
    if (count($parts) > 4) {
      return NULL;
    }
    $values = [];
    foreach ($parts as $part) {
      if (preg_match('/^0x[0-9a-f]*$/', $part) === 1) {
        $values[] = $part === '0x' ? 0 : hexdec(substr($part, 2));
      }
      elseif (preg_match('/^0[0-7]*$/', $part) === 1) {
        $values[] = octdec($part);
      }
      elseif (preg_match('/^[1-9][0-9]{0,11}$/', $part) === 1) {
        $values[] = (int) $part;
      }
      else {
        return NULL;
      }
    }
    $last = array_pop($values);
    $address = 0;
    foreach ($values as $index => $value) {
      if ($value > 255) {
        return NULL;
      }
      $address += (int) $value << (8 * (3 - $index));
    }
    if ($last > 256 ** (4 - count($values)) - 1) {
      return NULL;
    }
    // long2ip() is typed string|false before PHP 8.4.
    return long2ip($address + (int) $last) ?: NULL;
  }

  /**
   * Whether a name is a syntactically valid host name.
   *
   * Underscores are accepted because container service names use them.
   */
  private static function isValidHostname(string $host): bool {
    if ($host === '' || strlen($host) > 253) {
      return FALSE;
    }
    foreach (explode('.', $host) as $label) {
      if (preg_match('/^[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?$/', $label) !== 1) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Whether a packed address is inside a packed network of a prefix length.
   */
  private static function inBlock(string $address, string $network, int $prefix): bool {
    $bytes = intdiv($prefix, 8);
    if (strncmp($address, $network, $bytes) !== 0) {
      return FALSE;
    }
    $bits = $prefix % 8;
    if ($bits === 0) {
      return TRUE;
    }
    $mask = (0xff << (8 - $bits)) & 0xff;
    return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
  }

}
