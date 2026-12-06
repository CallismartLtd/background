<?php
/**
 * "Every N days" matcher file.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Schedule\DayMatchers;

use Callismart\Background\Translation;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Matches every Nth day, counted from a fixed universal epoch —
 * deliberately NOT from when this task/matcher happened to be
 * constructed.
 *
 * The scheduler rebuilds every ScheduledTask from scratch on every run
 * (cron, the command line): nothing persists in memory between runs.
 * An anchor tied to construction time would therefore silently shift
 * every tick, collapsing "every 4 days" down to "whatever day the
 * next tick happens to land on". Anchoring to a fixed epoch instead
 * makes matches() a pure function of the calendar date — stable no
 * matter how many times the process restarts.
 */
final class EveryNDays implements DayMatcher {

	/**
	 * Fixed reference date ("day zero") every cadence counts from.
	 * Arbitrary but must never change once tasks are relying on it —
	 * changing it would shift every existing every_days() schedule.
	 */
	private const EPOCH = '1970-01-01';

	/**
	 * Epoch as a DateTimeImmutable, built once.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $epoch;

	/**
	 * Constructor.
	 *
	 * @param int $n Run every N days. Must be >= 1.
	 * @throws InvalidArgumentException If $n < 1.
	 */
	public function __construct( private int $n ) {
		if ( $n < 1 ) {
			throw new InvalidArgumentException( 'EveryNDays: n must be at least 1.' );
		}

		$this->epoch = new DateTimeImmutable( self::EPOCH, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function matches( DateTimeImmutable $date ) : bool {
		// The calendar date in the date's own time zone, counted as a UTC
		// day, so a task in any time zone keeps the same cadence.
		$target_date = new DateTimeImmutable( $date->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );

		// %a is the total day count, always non-negative regardless of
		// direction — the epoch is always in the past for any real date.
		$diff_days = (int) $this->epoch->diff( $target_date )->format( '%a' );

		return 0 === $diff_days % $this->n;
	}

	/**
	 * {@inheritdoc}
	 */
	public function describe() : string {
		/* translators: %d: number of days. */
		return sprintf( Translation::__( 'Every %d day(s)' ), $this->n );
	}
}
