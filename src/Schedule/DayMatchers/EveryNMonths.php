<?php
/**
 * "Every N months" matcher file.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Schedule\DayMatchers;

use Callismart\Background\Translation;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Matches a specific day-of-month, but only every Nth calendar month,
 * counted from a fixed epoch month — deliberately NOT from when this
 * task/matcher happened to be constructed.
 *
 * The scheduler rebuilds every ScheduledTask from scratch on every run
 * (cron, the command line): nothing persists in memory between runs.
 * An anchor tied to construction time would therefore silently shift
 * every tick, breaking the "every N months" cadence. Anchoring to a
 * fixed epoch month instead makes matches() a pure function of the
 * calendar date — stable no matter how many times the process restarts.
 */
final class EveryNMonths implements DayMatcher {

	/**
	 * Fixed reference month ("month zero") every cadence counts from.
	 * Arbitrary but must never change once tasks are relying on it —
	 * changing it would shift every existing every_months() schedule.
	 */
	private const EPOCH_MONTH_INDEX = 0; // January, year 0 — i.e. absolute month index with no offset.

	/**
	 * Constructor.
	 *
	 * @param int $n            Run every N months. Must be >= 1.
	 * @param int $day_of_month Day of month to run on, 1-28.
	 * @throws InvalidArgumentException On invalid $n or $day_of_month.
	 */
	public function __construct(
		private int $n,
		private int $day_of_month
	) {
		if ( $n < 1 ) {
			throw new InvalidArgumentException( 'EveryNMonths: n must be at least 1.' );
		}

		if ( $day_of_month < 1 || $day_of_month > 28 ) {
			throw new InvalidArgumentException(
				'EveryNMonths: day of month must be between 1 and 28.'
			);
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function matches( DateTimeImmutable $date ) : bool {
		if ( (int) $date->format( 'd' ) !== $this->day_of_month ) {
			return false;
		}

		$target_month_index = ( (int) $date->format( 'Y' ) * 12 ) + ( (int) $date->format( 'n' ) - 1 );
		$diff_months        = $target_month_index - self::EPOCH_MONTH_INDEX;

		// Defensive floor-modulo — every realistic date is long after the
		// epoch, but this keeps the result well-defined either way.
		return ( ( $diff_months % $this->n ) + $this->n ) % $this->n === 0;
	}

	/**
	 * {@inheritdoc}
	 */
	public function describe() : string {
		/* translators: %d: day of the month. */
		$monthly = Translation::__( 'Monthly on day %d' );

		/* translators: 1: number of months. 2: day of the month. */
		$every = Translation::__( 'Every %1$d month(s) on day %2$d' );

		return 1 === $this->n
			? sprintf( $monthly, $this->day_of_month )
			: sprintf( $every, $this->n, $this->day_of_month );
	}
}
