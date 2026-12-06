<?php
/**
 * Pause signal that never pauses.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background;

/**
 * The default pause signal: background work always runs.
 */
final class NeverPause implements PauseSignalInterface {

	/**
	 * Always carry on.
	 *
	 * @return string|null
	 */
	public function reason() : ?string {
		return null;
	}
}
