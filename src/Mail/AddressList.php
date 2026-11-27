<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Mail;

use Symfony\Component\Mime\Address;

/**
 * Splits and reads RFC 5322 address lists.
 *
 * Core hands mail around as strings ("Jane <jane@example.com>, Ops, Team
 * <ops@example.com>"), so splitting on every comma would cut quoted display
 * names in half. Commas inside quotes, angle brackets or comments are kept.
 */
final class AddressList {

  /**
   * Splits a header value into entries.
   *
   * @return list<string>
   *   Trimmed, non-empty entries.
   */
  public static function split(string $value): array {
    $entries = [];
    $current = '';
    $quoted = FALSE;
    $angle = 0;
    $comment = 0;
    $length = strlen($value);
    for ($i = 0; $i < $length; $i++) {
      $char = $value[$i];
      if ($char === '\\' && $quoted && $i + 1 < $length) {
        $current .= $char . $value[++$i];
        continue;
      }
      if ($char === '"' && !$comment) {
        $quoted = !$quoted;
      }
      elseif (!$quoted) {
        if ($char === '<') {
          $angle++;
        }
        elseif ($char === '>' && $angle > 0) {
          $angle--;
        }
        elseif ($char === '(') {
          $comment++;
        }
        elseif ($char === ')' && $comment > 0) {
          $comment--;
        }
        elseif (($char === ',' || $char === ';') && !$angle && !$comment) {
          $entries[] = $current;
          $current = '';
          continue;
        }
      }
      $current .= $char;
    }
    $entries[] = $current;
    return array_values(array_filter(array_map('trim', $entries), static fn (string $entry): bool => $entry !== ''));
  }

  /**
   * Returns the bare address of an entry, or NULL when it is not valid.
   */
  public static function address(string $entry): ?string {
    try {
      return Address::create(str_replace(["\r", "\n"], '', $entry))->getAddress();
    }
    catch (\Throwable) {
      return NULL;
    }
  }

}
