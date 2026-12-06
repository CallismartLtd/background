<?php
/**
 * Where the scheduler keeps its run history.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Schedule\State;

/**
 * Loads and saves the scheduler's state: for each task, when it first
 * appeared, when it last ran, when it runs next and its last error.
 *
 * The state is one small array, keyed by task ID, of plain strings, so
 * any key-value storage can hold it: the package has a file and an
 * in-memory store, and CallbackScheduleStateStore wraps an application's
 * own settings storage in two closures.
 *
 * The state must outlive the process: tasks are registered again on
 * every run, and only the stored history says what is due.
 */
interface ScheduleStateStoreInterface {

	/**
	 * The saved state, or an empty array.
	 *
	 * @return array<string, array<string, string|null>>
	 */
	public function load() : array;

	/**
	 * Replace the saved state.
	 *
	 * @param array<string, array<string, string|null>> $state
	 * @return void
	 */
	public function save( array $state ) : void;
}
