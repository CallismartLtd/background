<?php
/**
 * In-memory scheduler state.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Schedule\State;

/**
 * Keeps the scheduler's state for the life of the process: for tests and
 * long-running processes that never restart. Anything run from cron needs
 * a store that persists (FileScheduleStateStore, CallbackScheduleStateStore).
 */
final class InMemoryScheduleStateStore implements ScheduleStateStoreInterface {

	/**
	 * Constructor.
	 *
	 * @param array<string, array<string, string|null>> $state Initial state.
	 */
	public function __construct( private array $state = [] ) {}

	/**
	 * {@inheritdoc}
	 */
	public function load() : array {
		return $this->state;
	}

	/**
	 * {@inheritdoc}
	 */
	public function save( array $state ) : void {
		$this->state = $state;
	}
}
