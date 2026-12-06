<?php
/**
 * Shared engine of the storage adapters that keep jobs in a PHP array.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Queue\Storage;

use Callismart\Background\Queue\JobDTO;
use RuntimeException;

/**
 * Implements the whole storage contract on one array, the "state":
 *
 *   [
 *     'next_id'        => int,                     // Next job ID.
 *     'next_failed_id' => int,                     // Next archive entry ID.
 *     'jobs'           => [ id => row, ... ],      // The active queue.
 *     'failed'         => [ archive_id => row ],   // The failed jobs archive.
 *   ]
 *
 * A row is JobDTO::to_array(): dates as "Y-m-d H:i:s" strings in UTC, so
 * they compare correctly as strings and survive JSON. Archive rows also
 * have failed_at.
 *
 * Subclasses decide where the state lives: read_state() returns it and
 * write_state() runs a change on it with nothing else changing it at the
 * same time (a lock), then saves it.
 */
abstract class ArrayJobStorageAdapter implements JobStorageAdapterInterface {

	/**
	 * Queue order used by dequeue().
	 */
	private const QUEUE_RANK = [
		JobDTO::QUEUE_CRITICAL => 1,
		JobDTO::QUEUE_DEFAULT  => 2,
		JobDTO::QUEUE_LOW      => 3,
	];

	/**
	 * Read the current state.
	 *
	 * @return array{next_id: int, next_failed_id: int, jobs: array<int, array<string, mixed>>, failed: array<int, array<string, mixed>>}
	 */
	abstract protected function read_state() : array;

	/**
	 * Run a change on the state, exclusively, and save the result.
	 *
	 * @template T
	 * @param callable(array): array{0: array, 1: T} $change Receives the state; returns [ new state, return value ].
	 * @return T
	 */
	abstract protected function write_state( callable $change ) : mixed;

	/**
	 * An empty state.
	 *
	 * @return array{next_id: int, next_failed_id: int, jobs: array, failed: array}
	 */
	protected static function empty_state() : array {
		return [ 'next_id' => 1, 'next_failed_id' => 1, 'jobs' => [], 'failed' => [] ];
	}

	/**
	 * Fill in missing parts of a state read from storage.
	 *
	 * @param mixed $state
	 * @return array{next_id: int, next_failed_id: int, jobs: array, failed: array}
	 */
	protected static function normalize_state( mixed $state ) : array {
		$state = is_array( $state ) ? $state + static::empty_state() : static::empty_state();

		$state['jobs']   = is_array( $state['jobs'] ) ? $state['jobs'] : [];
		$state['failed'] = is_array( $state['failed'] ) ? $state['failed'] : [];

		// Never hand out an ID that is already used.
		$used_ids = array_merge(
			[ 0 ],
			array_map( 'intval', array_keys( $state['jobs'] ) ),
			array_map( static fn ( mixed $row ) : int => (int) ( $row['id'] ?? 0 ), $state['failed'] )
		);

		$state['next_id']        = max( 1, (int) $state['next_id'], max( $used_ids ) + 1 );
		$state['next_failed_id'] = max( 1, (int) $state['next_failed_id'], max( array_merge( [ 0 ], array_map( 'intval', array_keys( $state['failed'] ) ) ) ) + 1 );

		return $state;
	}

	/*
	|------------------
	| Write operations
	|------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function enqueue( JobDTO $job ) : JobDTO {
		return $this->write_state(
			static function ( array $state ) use ( $job ) : array {
				$id  = $state['next_id']++;
				$job = $job->with( JobDTO::KEY_ID, $id );

				$state['jobs'][ $id ] = $job->to_array();

				return [ $state, $job ];
			}
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function dequeue( ?string $queue = null ) : ?JobDTO {
		return $this->write_state(
			function ( array $state ) use ( $queue ) : array {
				$now  = $this->now();
				$best = null;

				foreach ( $state['jobs'] as $id => $row ) {
					if ( ! in_array( $row['status'], [ JobDTO::STATUS_PENDING, JobDTO::STATUS_RETRYING ], true ) ) {
						continue;
					}

					if ( (string) $row['available_at'] > $now || ( null !== $queue && $row['queue'] !== $queue ) ) {
						continue;
					}

					if ( null === $best || $this->claim_order( $row, (int) $id ) < $this->claim_order( $state['jobs'][ $best ], $best ) ) {
						$best = (int) $id;
					}
				}

				if ( null === $best ) {
					return [ $state, null ];
				}

				$row               = $state['jobs'][ $best ];
				$row['status']     = JobDTO::STATUS_RUNNING;
				$row['started_at'] = $now;
				$row['attempts']   = (int) $row['attempts'] + 1;

				$state['jobs'][ $best ] = $row;

				return [ $state, $this->row_to_dto( $row ) ];
			}
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_job( JobDTO $job ) : JobDTO {
		$id = $this->require_id( $job );

		$this->write_state(
			static function ( array $state ) use ( $job, $id ) : array {
				if ( isset( $state['jobs'][ $id ] ) ) {
					$row               = $job->to_array();
					$row['created_at'] = $state['jobs'][ $id ]['created_at'];

					$state['jobs'][ $id ] = $row;
				}

				return [ $state, null ];
			}
		);

		return clone $job;
	}

	/**
	 * {@inheritdoc}
	 */
	public function remove_job( JobDTO $job ) : bool {
		$id = (int) $job->get( JobDTO::KEY_ID );

		if ( $id < 1 ) {
			return false;
		}

		return $this->write_state(
			static function ( array $state ) use ( $id ) : array {
				if ( ! isset( $state['jobs'][ $id ] ) ) {
					return [ $state, false ];
				}

				unset( $state['jobs'][ $id ] );

				return [ $state, true ];
			}
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function archive_failed_job( JobDTO $job ) : bool {
		$id = (int) $job->get( JobDTO::KEY_ID );

		if ( $id < 1 ) {
			return false;
		}

		return $this->write_state(
			function ( array $state ) use ( $job, $id ) : array {
				return [ $this->archive_into( $state, $job->to_array() + [ 'id' => $id ] ), true ];
			}
		);
	}

	/*
	|-----------------------
	| Single-record lookups
	|-----------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function get_job_by_id( int $id ) : ?JobDTO {
		$row = $this->read_state()['jobs'][ $id ] ?? null;

		return is_array( $row ) ? $this->row_to_dto( $row ) : null;
	}

	/*
	|--------------------
	| Listing operations
	|--------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function get_jobs_by_status( int $page, int $limit, string $status, ?string $queue = null ) : array {
		return $this->get_jobs( $page, $limit, $queue, $status );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_jobs( int $page, int $limit, ?string $queue = null, ?string $status = null, ?string $job_class = null ) : array {
		$rows = $this->matching_jobs( $queue, $status, $job_class );

		uasort(
			$rows,
			static fn ( array $a, array $b ) : int => [ (string) $a['created_at'], (int) $a['id'] ] <=> [ (string) $b['created_at'], (int) $b['id'] ]
		);

		return array_map( [ $this, 'row_to_dto' ], $this->page( $rows, $page, $limit ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_failed_jobs( int $page, int $limit, ?string $queue = null, ?string $job_class = null ) : array {
		$rows = $this->matching_failed( $queue, $job_class );

		uksort(
			$rows,
			static fn ( int $a, int $b ) : int => [ (string) $rows[ $b ]['failed_at'], $b ] <=> [ (string) $rows[ $a ]['failed_at'], $a ]
		);

		return array_map( [ $this, 'failed_row_to_dto' ], $this->page( $rows, $page, $limit ) );
	}

	/*
	|---------------------
	| Counting operations
	|---------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function count_jobs_by_status( string $status, ?string $queue = null ) : int {
		return count( $this->matching_jobs( $queue, $status, null ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function count_jobs( ?string $queue = null, ?string $status = null, ?string $job_class = null ) : int {
		return count( $this->matching_jobs( $queue, $status, $job_class ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function count_failed_jobs( ?string $queue = null, ?string $job_class = null ) : int {
		return count( $this->matching_failed( $queue, $job_class ) );
	}

	/*
	|-----------------------
	| Maintenance operations
	|-----------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function release_stale_running_jobs( int $timeout_seconds = 300 ) : int {
		$cutoff = $this->now( -$timeout_seconds );

		return $this->write_state(
			function ( array $state ) use ( $cutoff ) : array {
				$released = 0;

				foreach ( $state['jobs'] as $id => $row ) {
					if ( JobDTO::STATUS_RUNNING !== $row['status'] || null === $row['started_at'] || (string) $row['started_at'] > $cutoff ) {
						continue;
					}

					if ( (int) $row['attempts'] >= (int) $row['max_attempts'] ) {
						$row['status']        = JobDTO::STATUS_FAILED;
						$row['error_message'] = 'Worker timeout — max attempts exceeded.';

						$state = $this->archive_into( $state, $row );
					} else {
						$state['jobs'][ $id ]['status'] = JobDTO::STATUS_RETRYING;
					}

					++$released;
				}

				return [ $state, $released ];
			}
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function purge_completed_jobs( int $older_than_days = 7 ) : int {
		$cutoff = $this->now( -$older_than_days * 86400 );

		return $this->write_state(
			static function ( array $state ) use ( $cutoff ) : array {
				$purged = 0;

				foreach ( $state['jobs'] as $id => $row ) {
					if ( JobDTO::STATUS_COMPLETED === $row['status'] && null !== $row['completed_at'] && (string) $row['completed_at'] <= $cutoff ) {
						unset( $state['jobs'][ $id ] );
						++$purged;
					}
				}

				return [ $state, $purged ];
			}
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function purge_failed_jobs( int $older_than_days = 30 ) : int {
		$cutoff = $this->now( -$older_than_days * 86400 );

		return $this->write_state(
			static function ( array $state ) use ( $cutoff ) : array {
				$purged = 0;

				foreach ( $state['failed'] as $id => $row ) {
					if ( (string) $row['failed_at'] <= $cutoff ) {
						unset( $state['failed'][ $id ] );
						++$purged;
					}
				}

				return [ $state, $purged ];
			}
		);
	}

	/*
	|----------
	| Helpers
	|----------
	*/

	/**
	 * Move a job row into the archive and out of the active queue.
	 *
	 * @param array<string, mixed> $state
	 * @param array<string, mixed> $row   The job, with its ID.
	 * @return array<string, mixed> The new state.
	 */
	private function archive_into( array $state, array $row ) : array {
		$archive_id = $state['next_failed_id']++;

		$row['status']    = JobDTO::STATUS_FAILED;
		$row['failed_at'] = $this->now();

		$state['failed'][ $archive_id ] = $row;
		unset( $state['jobs'][ (int) $row['id'] ] );

		return $state;
	}

	/**
	 * Sort key of a claimable job: queue, priority, available_at, ID.
	 *
	 * @param array<string, mixed> $row
	 * @param int                  $id
	 * @return array<int, int|string>
	 */
	private function claim_order( array $row, int $id ) : array {
		return [ self::QUEUE_RANK[ $row['queue'] ] ?? 4, (int) $row['priority'], (string) $row['available_at'], $id ];
	}

	/**
	 * Active jobs matching the filters, keyed by ID.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function matching_jobs( ?string $queue, ?string $status, ?string $job_class ) : array {
		return array_filter(
			$this->read_state()['jobs'],
			static fn ( array $row ) : bool => ( null === $queue || $row['queue'] === $queue )
				&& ( null === $status || $row['status'] === $status )
				&& ( null === $job_class || $row['job_class'] === $job_class )
		);
	}

	/**
	 * Archived jobs matching the filters, keyed by archive ID.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function matching_failed( ?string $queue, ?string $job_class ) : array {
		return array_filter(
			$this->read_state()['failed'],
			static fn ( array $row ) : bool => ( null === $queue || $row['queue'] === $queue )
				&& ( null === $job_class || $row['job_class'] === $job_class )
		);
	}

	/**
	 * One page of rows.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @param int                              $page  1-indexed; values below 1 count as 1.
	 * @param int                              $limit Rows per page.
	 * @return array<int, array<string, mixed>>
	 */
	private function page( array $rows, int $page, int $limit ) : array {
		return array_values( array_slice( $rows, ( max( 1, $page ) - 1 ) * max( 0, $limit ), max( 0, $limit ) ) );
	}

	/**
	 * The current UTC time as stored, optionally shifted.
	 *
	 * @param int $offset_seconds Seconds to add (negative for the past).
	 * @return string
	 */
	protected function now( int $offset_seconds = 0 ) : string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset_seconds );
	}

	/**
	 * The ID of a job that must have one.
	 *
	 * @param JobDTO $job
	 * @return int
	 * @throws RuntimeException When it has none.
	 */
	private function require_id( JobDTO $job ) : int {
		$id = (int) $job->get( JobDTO::KEY_ID );

		if ( $id < 1 ) {
			throw new RuntimeException( static::class . ': cannot update a job that has no ID.' );
		}

		return $id;
	}

	/**
	 * Build a JobDTO from an active row.
	 *
	 * @param array<string, mixed> $row
	 * @return JobDTO
	 */
	protected function row_to_dto( array $row ) : JobDTO {
		return new JobDTO( array_intersect_key( $row, array_flip( self::job_keys() ) ) );
	}

	/**
	 * Build a JobDTO from an archive row: the original ID, status failed,
	 * and available_at holding the time it failed.
	 *
	 * @param array<string, mixed> $row
	 * @return JobDTO
	 */
	protected function failed_row_to_dto( array $row ) : JobDTO {
		$row[ JobDTO::KEY_STATUS ]       = JobDTO::STATUS_FAILED;
		$row[ JobDTO::KEY_AVAILABLE_AT ] = $row['failed_at'];

		return $this->row_to_dto( $row );
	}

	/**
	 * The JobDTO field names.
	 *
	 * @return string[]
	 */
	private static function job_keys() : array {
		return [
			JobDTO::KEY_ID, JobDTO::KEY_JOB_CLASS, JobDTO::KEY_QUEUE, JobDTO::KEY_PRIORITY, JobDTO::KEY_STATUS,
			JobDTO::KEY_PAYLOAD, JobDTO::KEY_ATTEMPTS, JobDTO::KEY_MAX_ATTEMPTS, JobDTO::KEY_AVAILABLE_AT,
			JobDTO::KEY_CREATED_AT, JobDTO::KEY_STARTED_AT, JobDTO::KEY_COMPLETED_AT, JobDTO::KEY_RESULT,
			JobDTO::KEY_ERROR_MESSAGE,
		];
	}
}
