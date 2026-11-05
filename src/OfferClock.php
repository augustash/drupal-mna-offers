<?php

namespace Drupal\mna_offers;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Resolves "today" in the site's timezone and the cache lifetime that implies.
 *
 * Date-driven visibility is only as trustworthy as its caching. A rendered
 * offers page that was cached yesterday would happily keep serving an expired
 * offer, so every consumer of an offer date window asks this service how long
 * that answer stays true.
 */
class OfferClock {

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Constructs the clock.
   */
  public function __construct(TimeInterface $time, ConfigFactoryInterface $config_factory) {
    $this->time = $time;
    $this->configFactory = $config_factory;
  }

  /**
   * Returns the site's current date.
   *
   * Deliberately the *site* timezone rather than the visitor's: a dealer in
   * Minnesota decides when their promotion ends, not a visitor's browser.
   *
   * @return string
   *   Today's date as Y-m-d.
   */
  public function today(): string {
    return $this->now()->format('Y-m-d');
  }

  /**
   * Returns the current time in the site timezone.
   *
   * @return \DateTimeImmutable
   *   The current time.
   */
  public function now(): \DateTimeImmutable {
    return (new \DateTimeImmutable('@' . $this->time->getRequestTime()))
      ->setTimezone($this->getTimezone());
  }

  /**
   * Returns the site's configured timezone.
   *
   * @return \DateTimeZone
   *   The site timezone.
   */
  public function getTimezone(): \DateTimeZone {
    $zone = $this->configFactory->get('system.date')->get('timezone.default')
      ?: @date_default_timezone_get()
      ?: 'UTC';
    try {
      return new \DateTimeZone($zone);
    }
    catch (\Exception $e) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Returns the seconds remaining until the site's next midnight.
   *
   * Anything whose output depends on today's date is only valid until the date
   * changes, so this is the correct max-age for rendered offer output.
   *
   * @return int
   *   Seconds until midnight, always at least 60 to avoid cache stampedes.
   */
  public function secondsUntilMidnight(): int {
    $now = $this->now();
    $midnight = $now->modify('tomorrow midnight');
    $seconds = $midnight->getTimestamp() - $now->getTimestamp();
    return max(60, $seconds);
  }

}
