<?php

namespace Drupal\mna_offers;

/**
 * Keeps a coupon's printed expiry line truthful to the offer's end date.
 *
 * The coupon paragraph has a free-text expiration field that visitors read,
 * and the offer now has a real end date that decides visibility. Two sources
 * of truth drift, so whenever an editor changes the end date the printed line
 * is rewritten from it. The dealer's own wording is kept where possible: a line
 * that already names the new date is left untouched, and a rewritten line keeps
 * the prefix the dealer used ("Ends", "Offer ends", or none at all).
 */
class ExpirationText {

  /**
   * Constructs the service.
   */
  public function __construct(
    protected LegacyExpirationParser $parser,
  ) {}

  /**
   * Returns the expiry line an offer should print for its end date.
   *
   * @param string|null $current
   *   The line currently on the coupon.
   * @param string|null $end_date
   *   The offer's end date as Y-m-d, or NULL for no end date.
   * @param string $default_prefix
   *   The prefix to use when the current line gives none to copy.
   * @param int|null $reference
   *   A timestamp to read a line with no year against, such as "Ends November
   *   20". Without one such a line is not recognised as a date.
   *
   * @return string|null
   *   The line to store, or NULL to leave the field empty.
   */
  public function rewrite(?string $current, ?string $end_date, string $default_prefix = 'Expires', ?int $reference = NULL): ?string {
    $current = $current !== NULL ? trim($current) : NULL;
    $parsed = ($current !== NULL && $current !== '') ? $this->parser->parse($current, $reference) : NULL;

    if ($end_date === NULL) {
      // A line that states a date would now be a false claim. A line that
      // states no date ("Limited time only") is still true, so it stays.
      if ($parsed && $parsed['date'] !== NULL) {
        return NULL;
      }
      return ($current === '') ? NULL : $current;
    }

    if ($parsed && $parsed['date'] === $end_date) {
      return $current;
    }

    $prefix = $this->prefix($current, $reference);
    if ($prefix === NULL) {
      $prefix = $default_prefix;
    }
    return trim($prefix . ' ' . $this->format($end_date));
  }

  /**
   * Formats a date the way the dealer sites write them: "September 30th, 2026".
   */
  public function format(string $date): string {
    $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
    return $dt ? $dt->format('F jS, Y') : $date;
  }

  /**
   * Returns the words in front of the date in an existing line.
   *
   * @param string|null $line
   *   The line.
   * @param int|null $reference
   *   A timestamp to read a line with no year against.
   *
   * @return string|null
   *   The prefix, an empty string when the line is only a date, or NULL when
   *   there is no dated line to learn from.
   */
  public function prefix(?string $line, ?int $reference = NULL): ?string {
    if ($line === NULL || trim($line) === '') {
      return NULL;
    }
    $parsed = $this->parser->parse($line, $reference);
    if ($parsed['date'] === NULL) {
      return NULL;
    }
    $months = 'jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec';
    if (!preg_match('/\b(?:' . $months . ')[a-z]*\.?\s|\b\d{1,4}[\/\-.]/i', $line, $m, PREG_OFFSET_CAPTURE)) {
      return NULL;
    }
    // A range such as "Valid May 1 - July 31" has no single prefix worth
    // copying, so fall back to the default.
    if ($parsed['confidence'] === 'range_end') {
      return NULL;
    }
    return rtrim(substr($line, 0, $m[0][1]), " \t:.-,");
  }

}
