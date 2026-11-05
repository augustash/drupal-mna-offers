<?php

namespace Drupal\mna_offers;

/**
 * Turns legacy free-text expiration strings into real dates.
 *
 * The old field_expiration was a plain string, so a decade of editors filled it
 * with whatever read well on the page: "Expires June 30, 2018", "EXP. 7/31/17",
 * "Valid May 1 - July 31, 2019", and occasionally a date that does not exist,
 * such as "Feb 30, 2019". This parser recovers a usable end date where one is
 * genuinely present and refuses to guess when it is not, because a wrong date
 * silently republishes a dead promotion or hides a live one.
 */
class LegacyExpirationParser {

  /**
   * Leading words editors put in front of the actual date.
   */
  const PREFIXES = [
    'expiration date', 'expiration', 'expires on', 'expires', 'expire',
    'exp. date', 'exp.', 'exp', 'offer ends on', 'offer ends', 'ends on',
    'ends', 'valid through', 'valid thru', 'valid until', 'valid til',
    'good through', 'good thru', 'good until', 'through', 'thru', 'until',
  ];

  /**
   * Parses a legacy expiration string.
   *
   * @param string $raw
   *   The original field_expiration value.
   * @param int|null $reference
   *   A timestamp from when the text was written, usually the component's last
   *   change. Lets "Offer ends November 20." resolve to the next November 20th
   *   after that moment instead of being thrown away for having no year.
   *
   * @return array
   *   An array with:
   *   - date: string|null, the parsed date as Y-m-d.
   *   - confidence: string, one of 'exact', 'range_end', 'inferred_year' or
   *     'none'.
   *   - reason: string, why parsing failed, empty when it succeeded.
   */
  public function parse(string $raw, ?int $reference = NULL): array {
    $text = trim($raw);
    if ($text === '') {
      return ['date' => NULL, 'confidence' => 'none', 'reason' => 'empty'];
    }

    $normalized = $this->normalize($text);
    $confidence = 'exact';

    // "Valid May 1 - July 31, 2019" describes a window; the end of that window
    // is the expiration, so keep only the text after the dash.
    // The separator must be whitespace-delimited so the hyphens inside an ISO
    // date such as "2025-03-05" are not mistaken for a range.
    if (preg_match('/^(.*?)\s+(?:-|–|—|to|through|thru)\s+(.+)$/i', $normalized, $m)) {
      $tail = trim($m[2]);
      // Only treat it as a range when the tail actually looks like a date.
      if (preg_match('/\d/', $tail)) {
        $normalized = $tail;
        $confidence = 'range_end';
      }
    }

    $candidate = $this->extractDate($normalized);
    if ($candidate === NULL && $reference !== NULL) {
      $candidate = $this->extractDateWithoutYear($normalized, $reference);
      if ($candidate !== NULL) {
        $confidence = 'inferred_year';
      }
    }
    if ($candidate === NULL) {
      return ['date' => NULL, 'confidence' => 'none', 'reason' => 'no date found'];
    }

    [$year, $month, $day] = $candidate;

    if (!checkdate($month, $day, $year)) {
      return [
        'date' => NULL,
        'confidence' => 'none',
        'reason' => sprintf('not a real date (%04d-%02d-%02d)', $year, $month, $day),
      ];
    }

    return [
      'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
      'confidence' => $confidence,
      'reason' => '',
    ];
  }

  /**
   * Finds an expiry statement inside running text, such as a description.
   *
   * Offer components with no expiration field still tell visitors when an
   * offer ends, in a sentence like "Offer ends 11/20/2026". Only a sentence
   * that says so is read: a date on its own ("since 1935", "call by 5/1") is
   * not treated as the offer's end.
   *
   * @param string $text
   *   Plain text or HTML.
   * @param int|null $reference
   *   When the text was written, for dates without a year.
   *
   * @return array|null
   *   The parse result plus 'sentence', or NULL when no sentence states an end.
   */
  public function findInText(string $text, ?int $reference = NULL): ?array {
    $plain = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", $text)), ENT_QUOTES | ENT_HTML5);
    $keyword = '/\b(?:offer\s+ends?|expires?|expiration(?:\s+date)?|exp\.|ends|valid\s+(?:through|thru|until|til)|good\s+(?:through|thru|until))\b/i';
    foreach (preg_split('/(?<=[.!?])\s+|\n+/', $plain) as $sentence) {
      $sentence = trim($sentence);
      if ($sentence === '' || !preg_match($keyword, $sentence, $m, PREG_OFFSET_CAPTURE)) {
        continue;
      }
      $result = $this->parse(substr($sentence, $m[0][1]), $reference);
      if ($result['date'] !== NULL) {
        return $result + ['sentence' => $sentence];
      }
    }
    return NULL;
  }

  /**
   * Lowercases, strips prefixes and ordinal suffixes.
   */
  protected function normalize(string $text): string {
    $text = strtolower($text);
    $text = str_replace(['&nbsp;', "\xc2\xa0"], ' ', $text);
    $text = trim($text, " \t\n\r\0\x0B.,:;!*");

    foreach (self::PREFIXES as $prefix) {
      if (str_starts_with($text, $prefix)) {
        $text = trim(substr($text, strlen($prefix)), " \t.,:;-");
        break;
      }
    }

    // "31st" -> "31", "20th" -> "20".
    $text = preg_replace('/(\d+)(st|nd|rd|th)\b/', '$1', $text);

    return trim($text);
  }

  /**
   * Pulls a year/month/day triple out of normalized text.
   *
   * @return array|null
   *   [year, month, day] or NULL when nothing date-like is present.
   */
  protected function extractDate(string $text): ?array {
    // Month name followed by day and year: "june 30, 2018".
    if (preg_match('/\b([a-z]{3,9})\.?\s+(\d{1,2})\b(?:\s*,)?\s*(\d{4})\b/', $text, $m)) {
      $month = $this->monthNumber($m[1]);
      if ($month !== NULL) {
        return [(int) $m[3], $month, (int) $m[2]];
      }
    }

    // Day before month name: "30 june 2018".
    if (preg_match('/\b(\d{1,2})\s+([a-z]{3,9})\.?\s*,?\s*(\d{4})\b/', $text, $m)) {
      $month = $this->monthNumber($m[2]);
      if ($month !== NULL) {
        return [(int) $m[3], $month, (int) $m[1]];
      }
    }

    // Numeric with a four digit year: "7/31/2017" or "2017-07-31".
    if (preg_match('/\b(\d{4})[\/\-\.](\d{1,2})[\/\-\.](\d{1,2})\b/', $text, $m)) {
      return [(int) $m[1], (int) $m[2], (int) $m[3]];
    }
    if (preg_match('/\b(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{4})\b/', $text, $m)) {
      return [(int) $m[3], (int) $m[1], (int) $m[2]];
    }

    // Numeric with a two digit year: "7/31/17". These sites launched well after
    // 2000, so a two digit year always belongs to the 2000s.
    if (preg_match('/\b(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{2})\b/', $text, $m)) {
      return [2000 + (int) $m[3], (int) $m[1], (int) $m[2]];
    }

    // Month name and year only: "june 2018" means the end of that month.
    if (preg_match('/\b([a-z]{3,9})\.?\s*,?\s*(\d{4})\b/', $text, $m)) {
      $month = $this->monthNumber($m[1]);
      if ($month !== NULL) {
        $year = (int) $m[2];
        return [$year, $month, (int) date('t', mktime(0, 0, 0, $month, 1, $year))];
      }
    }

    return NULL;
  }

  /**
   * Resolves a month and day with no year against when the text was written.
   *
   * @return array|null
   *   [year, month, day] or NULL when there is no month name and day.
   */
  protected function extractDateWithoutYear(string $text, int $reference): ?array {
    if (!preg_match('/\b([a-z]{3,9})\.?\s+(\d{1,2})\b/', $text, $m)) {
      return NULL;
    }
    $month = $this->monthNumber($m[1]);
    if ($month === NULL) {
      return NULL;
    }
    $day = (int) $m[2];
    $written = (new \DateTimeImmutable('@' . $reference))->format('Y-m-d');
    $year = (int) substr($written, 0, 4);
    // A date earlier in the year than the moment it was typed must mean next
    // year: nobody writes an offer that has already ended.
    if (sprintf('%04d-%02d-%02d', $year, $month, $day) < $written) {
      $year++;
    }
    return [$year, $month, $day];
  }

  /**
   * Converts a month name or abbreviation to its number.
   */
  protected function monthNumber(string $name): ?int {
    $months = [
      'jan' => 1,
      'feb' => 2,
      'mar' => 3,
      'apr' => 4,
      'may' => 5,
      'jun' => 6,
      'jul' => 7,
      'aug' => 8,
      'sep' => 9,
      'oct' => 10,
      'nov' => 11,
      'dec' => 12,
    ];
    $key = substr($name, 0, 3);
    // Guard against words like "sale" or "offer" that start with month letters.
    $full = [
      1 => 'january',
      2 => 'february',
      3 => 'march',
      4 => 'april',
      5 => 'may',
      6 => 'june',
      7 => 'july',
      8 => 'august',
      9 => 'september',
      10 => 'october',
      11 => 'november',
      12 => 'december',
    ];
    if (!isset($months[$key])) {
      return NULL;
    }
    $number = $months[$key];
    if (!str_starts_with($full[$number], $name) && $name !== $key) {
      return NULL;
    }
    return $number;
  }

}
