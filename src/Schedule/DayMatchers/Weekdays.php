<?php
/**
 * Weekday-set matcher file.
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
 * Matches a set of one or more weekdays (0 = Sunday … 6 = Saturday).
 *
 * A single day gives the original weekly_on('sunday') behaviour;
 * multiple days allow patterns like "every Monday and Thursday".
 */
final class Weekdays implements DayMatcher {

	/**
	 * Weekday numbers this matcher fires on, 0 (Sunday) through 6 (Saturday).
	 *
	 * @var int[]
	 */
	private array $days;

	/**
	 * Constructor.
	 *
	 * @param int ...$days One or more of 0-6.
	 * @throws InvalidArgumentException If empty, or any value is out of range.
	 */
	public function __construct( int ...$days ) {
		if ( empty( $days ) ) {
			throw new InvalidArgumentException( 'Weekdays: at least one day is required.' );
		}

		foreach ( $days as $day ) {
			if ( $day < 0 || $day > 6 ) {
				throw new InvalidArgumentException(
					sprintf( 'Weekdays: "%d" is not a valid weekday. Use 0 (Sunday) through 6 (Saturday).', $day )
				);
			}
		}

		$this->days = array_values( array_unique( $days ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function matches( DateTimeImmutable $date ) : bool {
		return in_array( (int) $date->format( 'w' ), $this->days, true );
	}

	/**
	 * {@inheritdoc}
	 */
	public function describe() : string {
		$days = $this->days;
		sort( $days );

		/* translators: %s: weekday names, e.g. "Monday, Thursday". */
		return sprintf( Translation::__( 'Weekly on %s' ), implode( ', ', array_map( [ self::class, 'day_name' ], $days ) ) );
	}

	/**
	 * Translated name of a weekday.
	 *
	 * @param int $day 0 (Sunday) through 6 (Saturday).
	 * @return string
	 */
	public static function day_name( int $day ) : string {
		return match ( $day ) {
			0       => Translation::__( 'Sunday' ),
			1       => Translation::__( 'Monday' ),
			2       => Translation::__( 'Tuesday' ),
			3       => Translation::__( 'Wednesday' ),
			4       => Translation::__( 'Thursday' ),
			5       => Translation::__( 'Friday' ),
			default => Translation::__( 'Saturday' ),
		};
	}
}
