<?php
/**
 * In-memory storage adapter.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Queue\Storage;

/**
 * Keeps jobs in a PHP array for the life of the process.
 *
 * Nothing survives the request, and other processes cannot see the jobs,
 * so this adapter is for tests, for scripts that queue and work in the
 * same process, and for development. Use the database, Redis or file
 * adapter for real background work.
 */
class InMemoryJobStorageAdapter extends ArrayJobStorageAdapter {

	/**
	 * The jobs.
	 *
	 * @var array<string, mixed>
	 */
	private array $state;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->state = static::empty_state();
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_adapter_id() : string {
		return 'memory';
	}

	/**
	 * Forget every job and the failed jobs archive.
	 *
	 * @return void
	 */
	public function clear() : void {
		$this->state = static::empty_state();
	}

	/**
	 * {@inheritdoc}
	 */
	protected function read_state() : array {
		return $this->state;
	}

	/**
	 * {@inheritdoc}
	 */
	protected function write_state( callable $change ) : mixed {
		[ $this->state, $result ] = $change( $this->state );

		return $result;
	}
}
