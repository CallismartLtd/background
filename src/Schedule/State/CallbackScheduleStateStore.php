<?php
/**
 * Scheduler state kept by the application's own storage.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Schedule\State;

/**
 * Hands the state to two callbacks, so an application can keep it in its
 * own settings or options storage:
 *
 *   new CallbackScheduleStateStore(
 *       fn () => $settings->get( 'scheduler_state', [] ),
 *       fn ( array $state ) => $settings->set( 'scheduler_state', $state )
 *   );
 */
final class CallbackScheduleStateStore implements ScheduleStateStoreInterface {

	/**
	 * Loader: fn() : array.
	 *
	 * @var callable(): mixed
	 */
	private $loader;

	/**
	 * Saver: fn( array $state ) : void.
	 *
	 * @var callable(array): mixed
	 */
	private $saver;

	/**
	 * Constructor.
	 *
	 * @param callable(): mixed      $loader Returns the saved state; anything that is not an array counts as empty.
	 * @param callable(array): mixed $saver  Saves the state.
	 */
	public function __construct( callable $loader, callable $saver ) {
		$this->loader = $loader;
		$this->saver  = $saver;
	}

	/**
	 * {@inheritdoc}
	 */
	public function load() : array {
		$state = ( $this->loader )();

		return is_array( $state ) ? $state : [];
	}

	/**
	 * {@inheritdoc}
	 */
	public function save( array $state ) : void {
		( $this->saver )( $state );
	}
}
