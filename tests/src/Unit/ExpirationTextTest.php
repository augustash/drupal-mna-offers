<?php

namespace Drupal\Tests\mna_offers\Unit;

use Drupal\mna_offers\ExpirationText;
use Drupal\mna_offers\LegacyExpirationParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests keeping a coupon's printed expiry line in step with its end date.
 */
#[CoversClass(ExpirationText::class)]
#[Group('mna_offers')]
class ExpirationTextTest extends UnitTestCase {

  /**
   * Cases: current line, new end date, expected line.
   */
  public static function cases(): array {
    return [
      'line already names the date keeps its wording' => [
        'Ends November 20th, 2026',
        '2026-11-20',
        'Ends November 20th, 2026',
      ],
      'short month form that matches is kept' => [
        'Expires Nov 15, 2018',
        '2018-11-15',
        'Expires Nov 15, 2018',
      ],
      'new date keeps the dealer prefix' => [
        'Offer Ends September 30th, 2026',
        '2026-10-31',
        'Offer Ends October 31st, 2026',
      ],
      'new date keeps a bare date bare' => [
        'September 30th, 2026',
        '2026-12-01',
        'December 1st, 2026',
      ],
      'no line gets the default prefix' => [
        NULL,
        '2026-12-24',
        'Expires December 24th, 2026',
      ],
      'empty line gets the default prefix' => [
        '',
        '2026-12-22',
        'Expires December 22nd, 2026',
      ],
      'non-date line is replaced once a date exists' => [
        'Start your plan now!',
        '2027-01-03',
        'Expires January 3rd, 2027',
      ],
      'removing the date removes a dated line' => [
        'Expires June 30th, 2025',
        NULL,
        NULL,
      ],
      'removing the date keeps a non-date line' => [
        'Limited time only',
        NULL,
        'Limited time only',
      ],
      'no date and no line stays empty' => [
        NULL,
        NULL,
        NULL,
      ],
      'range is replaced with the default prefix' => [
        'Valid May 1 - July 31, 2019',
        '2019-08-31',
        'Expires August 31st, 2019',
      ],
      'a line with no year keeps its prefix' => [
        'Offer ends November 20',
        '2026-12-15',
        'Offer ends December 15th, 2026',
      ],
      'a line with no year that names the date is kept' => [
        'Offer ends November 20',
        '2026-11-20',
        'Offer ends November 20',
      ],
      'removing the date removes a line with no year' => [
        'Ends November 20',
        NULL,
        NULL,
      ],
    ];
  }

  /**
   * Tests each case.
   */
  #[DataProvider('cases')]
  public function testRewrite(?string $current, ?string $end_date, ?string $expected): void {
    $text = new ExpirationText(new LegacyExpirationParser());
    // Read as if today were October 1st, 2026.
    $this->assertSame($expected, $text->rewrite($current, $end_date, 'Expires', gmmktime(12, 0, 0, 10, 1, 2026)));
  }

}
