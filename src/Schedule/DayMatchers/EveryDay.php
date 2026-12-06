<?php
/**
 * "Every day" matcher file.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Schedule\DayMatchers;

use Callismart\Background\Translation;
use DateTimeImmutable;

/**
 * Matches every calendar date — the pattern behind daily()/daily_at().
 */
final class EveryDay implements DayMatcher {

	/**
	 * {@inheritdoc}
	 */
	public function matches( DateTimeImmutable $date ) : bool {
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function describe() : string {
		return Translation::__( 'Daily' );
	}
}
