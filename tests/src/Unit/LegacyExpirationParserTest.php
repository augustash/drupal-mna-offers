<?php

namespace Drupal\Tests\mna_offers\Unit;

use Drupal\mna_offers\LegacyExpirationParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests reading dates out of the old free-text expiration field.
 *
 * The first cases are every distinct expiration line found on a coupon that
 * was actually on a page across the Minnesota Air fleet in September 2026.
 */
#[CoversClass(LegacyExpirationParser::class)]
#[Group('mna_offers')]
class LegacyExpirationParserTest extends UnitTestCase {

  /**
   * Real lines from the fleet, and older shapes seen in coupons.
   */
  public static function lines(): array {
    return [
      'fleet: dotted two-digit year' => ['09.19.19', '2019-09-19', 'exact'],
      'fleet: Ends with ordinal' => ['Ends November 20th, 2026', '2026-11-20', 'exact'],
      'fleet: Ends September' => ['Ends September 30th, 2026', '2026-09-30', 'exact'],
      'fleet: slashed short year' => ['Expires 10/2/18', '2018-10-02', 'exact'],
      'fleet: Expires June 27th' => ['Expires June 27th, 2025', '2025-06-27', 'exact'],
      'fleet: Expires June 30th' => ['Expires June 30th, 2025', '2025-06-30', 'exact'],
      'fleet: Expires no ordinal' => ['Expires May 31, 2021', '2021-05-31', 'exact'],
      'fleet: abbreviated month' => ['Expires Nov 15, 2018', '2018-11-15', 'exact'],
      'fleet: bare date' => ['January 1st, 2028', '2028-01-01', 'exact'],
      'fleet: Offer Ends' => ['Offer Ends September 30th, 2026', '2026-09-30', 'exact'],
      'fleet: lowercase offer ends' => ['Offer ends November 20th, 2026', '2026-11-20', 'exact'],
      'fleet: not a date' => ['Start your plan for 2024 now!', NULL, 'none'],
      'fleet: no year, no reference' => ['Offer ends November 20.', NULL, 'none'],
      'range keeps its end' => ['Valid May 1 - July 31, 2019', '2019-07-31', 'range_end'],
      'EXP. prefix' => ['EXP. 7/31/17', '2017-07-31', 'exact'],
      'ISO date is not a range' => ['2025-03-05', '2025-03-05', 'exact'],
      'impossible date refused' => ['Expires Feb 30, 2019', NULL, 'none'],
      'month and year means month end' => ['Expires June 2018', '2018-06-30', 'exact'],
      'junk' => ['asdfsdf sdf', NULL, 'none'],
      'empty' => ['', NULL, 'none'],
    ];
  }

  /**
   * Tests each line.
   */
  #[DataProvider('lines')]
  public function testParse(string $raw, ?string $date, string $confidence): void {
    $result = (new LegacyExpirationParser())->parse($raw);
    $this->assertSame($date, $result['date']);
    $this->assertSame($confidence, $result['confidence']);
  }

  /**
   * A line with no year resolves to the next such date after it was written.
   */
  public function testYearIsInferredFromWhenTheLineWasWritten(): void {
    $parser = new LegacyExpirationParser();

    $written_in_october = strtotime('2025-10-01 12:00:00 UTC');
    $result = $parser->parse('Offer ends November 20.', $written_in_october);
    $this->assertSame('2025-11-20', $result['date']);
    $this->assertSame('inferred_year', $result['confidence']);

    // Written after November 20th, it can only mean next year.
    $written_in_december = strtotime('2025-12-02 12:00:00 UTC');
    $this->assertSame('2026-11-20', $parser->parse('Offer ends November 20.', $written_in_december)['date']);

    // A line that already has a year never uses the reference.
    $this->assertSame('exact', $parser->parse('Ends November 20th, 2026', $written_in_december)['confidence']);
  }

  /**
   * An end date stated in a description is found; other dates are not.
   */
  public function testFindInText(): void {
    $parser = new LegacyExpirationParser();
    $found = $parser->findInText('<p>Investing in better home comfort is even more rewarding during Carrier Cool Cash. Offer ends 11/20/2026</p><p>Request an estimate today!</p>');
    $this->assertSame('2026-11-20', $found['date']);
    $this->assertSame('Offer ends 11/20/2026', $found['sentence']);

    $this->assertSame('2025-06-30', $parser->findInText('Save $50. Valid through June 30, 2025. Not valid with other offers.')['date']);
    $this->assertNull($parser->findInText('Serving the valley since 1935. Call 555-0100.'));
    $this->assertNull($parser->findInText('<p>Receive $25.00 off Duct Cleaning. Call for details.</p>'));
  }

  /**
   * Words that start like months are not months.
   */
  public function testWordsThatLookLikeMonthsAreIgnored(): void {
    $parser = new LegacyExpirationParser();
    $this->assertNull($parser->parse('Marching into savings 2024', strtotime('2024-01-01'))['date']);
    $this->assertNull($parser->parse('Decent deals all season', strtotime('2024-01-01'))['date']);
  }

}
