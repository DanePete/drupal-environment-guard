<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\environment_guard\Policy\HostMatcher;
use Drupal\environment_guard\Policy\HttpMode;
use Drupal\environment_guard\Policy\HttpPolicy;
use Drupal\environment_guard\Policy\PatternList;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

// cspell:ignore notifyx xacme badexample notexample mple dple bücher bcher
// cspell:ignore BÜCHER straße strae strasse
/**
 * Tests name patterns and host patterns.
 */
#[CoversClass(PatternList::class)]
#[CoversClass(HostMatcher::class)]
#[CoversClass(HttpPolicy::class)]
#[Group('environment_guard')]
final class MatcherTest extends UnitTestCase {

  /**
   * Name patterns.
   */
  public function testPatternList(): void {
    $list = new PatternList(['commerce_payment.notify', 'acme_*', '*.webhook', ' ', 42, 'Mixed_Case', 'acme_*']);
    $this->assertSame(['commerce_payment.notify', 'acme_*', '*.webhook', 'Mixed_Case'], $list->all());
    $this->assertTrue($list->matches('commerce_payment.notify'));
    $this->assertFalse($list->matches('commerce_payment.notifyx'), 'Exact entries are anchored.');
    $this->assertTrue($list->matches('acme_sync'));
    $this->assertTrue($list->matches('acme_'));
    $this->assertFalse($list->matches('xacme_sync'));
    $this->assertTrue($list->matches('erp.webhook'));
    $this->assertTrue($list->matches('mixed_case'), 'Matching is case-insensitive.');
    $this->assertFalse($list->matches(''));
    $this->assertFalse((new PatternList([]))->matches('anything'));
    $this->assertTrue((new PatternList([]))->isEmpty());
    $this->assertTrue((new PatternList(['*']))->matches('anything.at.all'));
    // Regular expression characters are literal.
    $this->assertFalse((new PatternList(['a.c']))->matches('abc'));
    $this->assertTrue((new PatternList(['qa+*@example.com']))->matches('qa+orders@example.com'));
  }

  /**
   * A long list stays fast: exact entries are hashed.
   */
  public function testLargeList(): void {
    $patterns = [];
    for ($i = 0; $i < 20000; $i++) {
      $patterns[] = 'route_' . $i;
    }
    $patterns[] = 'wild_*';
    $list = new PatternList($patterns);
    $start = hrtime(TRUE);
    for ($i = 0; $i < 1000; $i++) {
      $list->matches('route_19999');
      $list->matches('wild_card');
      $list->matches('nothing');
    }
    $elapsed_ms = (hrtime(TRUE) - $start) / 1e6;
    $this->assertTrue($list->matches('route_19999'));
    $this->assertFalse($list->matches('route_20000'));
    $this->assertLessThan(250, $elapsed_ms, '3,000 lookups against 20,001 patterns take well under a second.');
  }

  /**
   * Host matching.
   *
   * @param list<string> $patterns
   *   Host patterns.
   * @param string $host
   *   The host.
   * @param bool $expected
   *   Whether it matches.
   */
  #[DataProvider('providerHosts')]
  public function testHostMatching(array $patterns, string $host, bool $expected): void {
    $this->assertSame($expected, (new HostMatcher($patterns))->matches($host));
  }

  /**
   * Data for testHostMatching().
   *
   * @return array<string, array{list<string>, string, bool}>
   *   Cases.
   */
  public static function providerHosts(): array {
    return [
      'exact' => [['api.example.com'], 'api.example.com', TRUE],
      'exact is case-insensitive' => [['API.Example.com'], 'api.EXAMPLE.com', TRUE],
      'exact ignores trailing dot' => [['api.example.com'], 'api.example.com.', TRUE],
      'exact does not match subdomain' => [['example.com'], 'api.example.com', FALSE],
      'wildcard matches subdomain' => [['*.example.com'], 'api.example.com', TRUE],
      'wildcard matches deep subdomain' => [['*.example.com'], 'a.b.example.com', TRUE],
      'wildcard does not match apex' => [['*.example.com'], 'example.com', FALSE],
      'wildcard does not match lookalike' => [['*.example.com'], 'badexample.com', FALSE],
      'leading dot matches apex' => [['.example.com'], 'example.com', TRUE],
      'leading dot matches subdomain' => [['.example.com'], 'erp.example.com', TRUE],
      'leading dot does not match lookalike' => [['.example.com'], 'notexample.com', FALSE],
      'star matches all' => [['*'], 'anything.example.net', TRUE],
      'ipv4 exact' => [['192.0.2.10'], '192.0.2.10', TRUE],
      'ipv4 cidr inside' => [['10.0.0.0/8'], '10.20.30.40', TRUE],
      'ipv4 cidr outside' => [['10.0.0.0/8'], '11.0.0.1', FALSE],
      'ipv4 cidr odd prefix inside' => [['192.0.2.128/25'], '192.0.2.200', TRUE],
      'ipv4 cidr odd prefix outside' => [['192.0.2.128/25'], '192.0.2.127', FALSE],
      'ipv4 cidr zero' => [['0.0.0.0/0'], '203.0.113.9', TRUE],
      'ipv6 bracketed' => [['2001:db8::1'], '[2001:db8::1]', TRUE],
      'ipv6 cidr' => [['fd00::/8'], '[fd12:3456::1]', TRUE],
      'ipv6 cidr does not match ipv4' => [['::/0'], '10.0.0.1', FALSE],
      'cidr does not match names' => [['10.0.0.0/8'], 'ten.example.com', FALSE],
      'ipv6 spelled differently' => [['2001:DB8:0:0::1'], '[2001:db8::1]', TRUE],
      // The spellings cURL connects to; each reaches 127.0.0.1.
      'ipv4 as one decimal number' => [['127.0.0.1'], '2130706433', TRUE],
      'ipv4 as hex' => [['127.0.0.1'], '0x7f000001', TRUE],
      'ipv4 with an octal part' => [['127.0.0.1'], '0177.0.0.1', TRUE],
      'ipv4 short form' => [['127.0.0.1'], '127.1', TRUE],
      'ipv4 three parts' => [['10.0.0.0/8'], '10.1.258', TRUE],
      'ipv4 numeric in a cidr' => [['127.0.0.0/8'], '2130706433', TRUE],
      'ipv4-mapped ipv6' => [['127.0.0.1'], '[::ffff:127.0.0.1]', TRUE],
      'ipv4-mapped ipv6 in a cidr' => [['127.0.0.0/8'], '[::ffff:7f00:1]', TRUE],
      'ipv4 part too large' => [['127.0.0.1'], '256.0.0.1', FALSE],
      'number too large' => [['255.255.255.255'], '4294967296', FALSE],
      'hex-looking name' => [['deadbeef'], 'deadbeef', TRUE],
      'octal-looking name is not an address' => [['8.0.0.8'], '08.0.0.8', FALSE],
      'single label' => [['solr'], 'solr', TRUE],
      'underscore label' => [['my_service'], 'my_service', TRUE],
      // cURL percent-decodes a host before it connects, whatever Guzzle
      // lets through.
      'percent-encoded dots' => [['127.0.0.1'], '127%2E0%2E0%2E1', TRUE],
      'percent-encoded dots in a cidr' => [['127.0.0.0/8'], '127%2e0%2e0%2e1', TRUE],
      'percent-encoded letter' => [['example.test'], 'exa%6Dple.test', TRUE],
      'percent-encoded, upper case, trailing dot' => [['example.test'], 'EXA%6Dple.TEST%2E', TRUE],
      'percent-encoded under a wildcard' => [['*.example.test'], 'api.exa%6dple.test', TRUE],
      'percent-encoded lookalike' => [['example.test'], 'exa%6Dple.test.evil', FALSE],
      'empty host' => [['*.example.com'], '', FALSE],
      'invalid pattern ignored' => [['exa mple.com'], 'exa mple.com', FALSE],
      'no patterns' => [[], 'example.com', FALSE],
    ];
  }

  /**
   * Internationalized names match their ASCII form.
   */
  public function testInternationalizedNames(): void {
    if (!function_exists('idn_to_ascii')) {
      $this->markTestSkipped('The intl extension is not available.');
    }
    $this->assertTrue((new HostMatcher(['bücher.example']))->matches('xn--bcher-kva.example'));
    $this->assertTrue((new HostMatcher(['xn--bcher-kva.example']))->matches('BÜCHER.example'));
    $this->assertTrue(HostMatcher::isValidPattern('*.bücher.example'));
    $this->assertTrue((new HostMatcher(['xn--bcher-kva.example']))->matches('b%C3%BCcher.example'), 'A percent-encoded internationalized name is decoded first.');
    // "ß" is converted as cURL converts it. Transitional rules (ICU before
    // 76, the intl polyfill) would turn the pattern into strasse.example, a
    // different domain, and let requests to the real one through.
    $this->assertTrue((new HostMatcher(['straße.example']))->matches('xn--strae-oqa.example'));
    $this->assertTrue((new HostMatcher(['xn--strae-oqa.example']))->matches('straße.example'));
    $this->assertFalse((new HostMatcher(['straße.example']))->matches('strasse.example'));
  }

  /**
   * Percent-encoded hosts are judged by the host they reach, in both lists.
   */
  public function testPercentEncodedHostsInPolicies(): void {
    $refused = new HttpPolicy(HttpMode::Denylist, [], ['erp.example.test', '127.0.0.1']);
    $this->assertFalse($refused->allows('erp.exa%6Dple.test'));
    $this->assertFalse($refused->allows('127%2E0%2E0%2E1'));
    $this->assertTrue($refused->allows('api.example.test'));
    $allowed = new HttpPolicy(HttpMode::Allowlist, ['api.example.test']);
    $this->assertTrue($allowed->allows('api.exa%6Dple.test'));
    $this->assertFalse($allowed->allows('erp.exa%6Dple.test'));
  }

  /**
   * Pattern validation.
   */
  #[DataProvider('providerValidity')]
  public function testPatternValidity(string $pattern, bool $valid): void {
    $this->assertSame($valid, HostMatcher::isValidPattern($pattern), $pattern);
  }

  /**
   * Data for testPatternValidity().
   *
   * @return array<string, array{string, bool}>
   *   Cases.
   */
  public static function providerValidity(): array {
    return [
      'host' => ['api.example.com', TRUE],
      'wildcard' => ['*.example.com', TRUE],
      'leading dot' => ['.example.com', TRUE],
      'star' => ['*', TRUE],
      'ipv4' => ['192.0.2.1', TRUE],
      'ipv6' => ['2001:db8::1', TRUE],
      'bracketed ipv6' => ['[2001:db8::1]', TRUE],
      'cidr' => ['10.0.0.0/8', TRUE],
      'cidr v6' => ['fd00::/8', TRUE],
      'cidr too long' => ['10.0.0.0/33', FALSE],
      'cidr v6 too long' => ['fd00::/129', FALSE],
      'cidr not a number' => ['10.0.0.0/x', FALSE],
      'cidr bad address' => ['10.0.0/8', FALSE],
      'url' => ['https://api.example.com', FALSE],
      'path' => ['example.com/path', FALSE],
      'port' => ['example.com:443', FALSE],
      'space' => ['exa mple.com', FALSE],
      'middle wildcard' => ['api.*.example.com', FALSE],
      'double dot' => ['example..com', FALSE],
      'dash start' => ['-example.com', FALSE],
      'label too long' => [str_repeat('a', 64) . '.com', FALSE],
      'empty' => ['', FALSE],
    ];
  }

}
