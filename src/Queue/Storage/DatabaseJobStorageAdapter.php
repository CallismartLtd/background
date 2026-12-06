<?php
/**
 * Database storage adapter.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Queue\Storage;

use Callismart\Background\Exceptions\StorageException;
use Callismart\Background\Queue\JobDTO;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\Inspection\Inspector;
use Callismart\DBPrism\Query\SQLBuilder;
use Callismart\DBPrism\Utils\CaseExpression;
use Callismart\DBPrism\Utils\Table;
use JsonException;
use RuntimeException;

/**
 * Keeps jobs in two database tables, through DBPrism: MySQL, MariaDB,
 * PostgreSQL or SQLite (requires callismart/dbprism).
 *
 *   $storage = new DatabaseJobStorageAdapter( $db, 'app_background_jobs', 'app_failed_jobs' );
 *   $storage->create_tables(); // Once, for example in an installer.
 *
 * A job is claimed in a transaction (with SELECT ... FOR UPDATE where the
 * database supports it), and the claim only succeeds while the job is
 * still pending or retrying, so two workers never get the same job, on
 * any of the supported databases.
 *
 * Payloads and results are stored as JSON. Dates are stored as UTC.
 * PostgreSQL stores JSON as jsonb, which does not keep the order of
 * object keys: a payload reads back with the same keys and values, but
 * maybe in another order.
 */
class DatabaseJobStorageAdapter implements JobStorageAdapterInterface {

	/**
	 * How many times dequeue() looks for another job when a worker
	 * claimed the one it found first.
	 */
	private const CLAIM_TRIES = 5;

	/**
	 * Constructor.
	 *
	 * @param Database $db           Database to use.
	 * @param string   $jobs_table   Table of the active queue, including any prefix.
	 * @param string   $failed_table Table of the failed jobs archive, including any prefix.
	 */
	public function __construct(
		private Database $db,
		private string $jobs_table = 'background_jobs',
		private string $failed_table = 'failed_jobs'
	) {}

	/**
	 * Create the two tables, unless they exist.
	 *
	 * @param string $jobs_prefix   Constraint name prefix of the queue table.
	 * @param string $failed_prefix Constraint name prefix of the archive table.
	 * @return bool True when both tables exist afterwards.
	 */
	public function create_tables( string $jobs_prefix = 'bg_jobs_', string $failed_prefix = 'bg_failed_jobs_' ) : bool {
		$inspector = new Inspector( $this->db );
		$ok        = true;

		foreach ( [
			DatabaseJobTables::jobs( $this->jobs_table, $jobs_prefix ),
			DatabaseJobTables::failed( $this->failed_table, $failed_prefix ),
		] as $table ) {
			if ( ! $inspector->table_exists( $table->get_name() ) ) {
				$ok = $this->create_table( $table ) && $ok;
			}
		}

		return $ok;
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
		$data = $this->dto_to_row( $job );

		// The database assigns the ID.
		unset( $data['id'] );

		$id = $this->db->insert( $this->jobs_table, $data );

		if ( false === $id || (int) $id < 1 ) {
			throw new StorageException(
				sprintf(
					'DatabaseJobStorageAdapter: failed to enqueue job "%s". DB error: %s',
					$job->get_job_class(),
					$this->db->get_last_error() ?? 'unknown'
				)
			);
		}

		return $job->with( JobDTO::KEY_ID, (int) $id );
	}

	/**
	 * {@inheritdoc}
	 */
	public function dequeue( ?string $queue = null ) : ?JobDTO {
		for ( $try = 0; $try < self::CLAIM_TRIES; $try++ ) {
			$claimed = $this->db->transactional( fn () : array|false|null => $this->claim_next( $queue ) );

			if ( null === $claimed ) {
				return null;
			}

			if ( false !== $claimed ) {
				return $this->row_to_dto( $claimed );
			}

			// Another worker claimed that job first: look again.
		}

		return null;
	}

	/**
	 * Find the next claimable job and claim it.
	 *
	 * @param string|null $queue
	 * @return array<string, mixed>|false|null The claimed row; false when another worker won it; null when none is due.
	 */
	private function claim_next( ?string $queue ) : array|false|null {
		$now = $this->now();

		$sql = $this->query()
			->select( '*' )->from( $this->jobs_table )
			->where_in( 'status', [ JobDTO::STATUS_PENDING, JobDTO::STATUS_RETRYING ] )
			->where( 'available_at', '<=', $now );

		if ( null !== $queue ) {
			$sql->where( 'queue', '=', $queue );
		}

		$sql->order_by_case(
			fn ( CaseExpression $case ) => $case
				->when( fn ( CaseExpression $q ) => $q->where( 'queue', '=', JobDTO::QUEUE_CRITICAL ), 1 )
				->when( fn ( CaseExpression $q ) => $q->where( 'queue', '=', JobDTO::QUEUE_DEFAULT ), 2 )
				->when( fn ( CaseExpression $q ) => $q->where( 'queue', '=', JobDTO::QUEUE_LOW ), 3 )
				->else( 4 ),
			'ASC'
		)
			->order_by( 'priority', 'ASC' )
			->order_by( 'available_at', 'ASC' )
			->order_by( 'id', 'ASC' )
			->limit( 1 )
			->lock_for_update();

		$row = $this->db->get_row( $sql->build(), $sql->get_bindings() );

		if ( ! is_array( $row ) || [] === $row ) {
			return null;
		}

		$attempts = (int) $row['attempts'] + 1;

		// Only claim it if it is still waiting: a worker that read the same
		// row (a database without row locks) updates nothing.
		$update = $this->query()
			->update( $this->jobs_table )
			->set(
				[
					'status'     => JobDTO::STATUS_RUNNING,
					'started_at' => $now,
					'attempts'   => $attempts,
				]
			)
			->where( 'id', '=', (int) $row['id'] )
			->where_in( 'status', [ JobDTO::STATUS_PENDING, JobDTO::STATUS_RETRYING ] );

		if ( 1 !== (int) $this->db->execute( $update->build(), $update->get_bindings() ) ) {
			return false;
		}

		$row['status']     = JobDTO::STATUS_RUNNING;
		$row['started_at'] = $now;
		$row['attempts']   = $attempts;

		return $row;
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_job( JobDTO $job ) : JobDTO {
		$id = (int) $job->get( JobDTO::KEY_ID );

		if ( $id < 1 ) {
			throw new RuntimeException( 'DatabaseJobStorageAdapter: cannot update a job that has no ID.' );
		}

		$data = $this->dto_to_row( $job );
		unset( $data['id'], $data['created_at'] ); // Never overwrite immutable fields.

		if ( false === $this->db->update( $this->jobs_table, $data, [ 'id' => $id ] ) ) {
			throw new StorageException(
				sprintf( 'DatabaseJobStorageAdapter: failed to update job %d. DB error: %s', $id, $this->db->get_last_error() ?? 'unknown' )
			);
		}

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

		return (int) $this->db->delete( $this->jobs_table, [ 'id' => $id ] ) > 0;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Copies the full job row to the archive table and removes it from
	 * the queue, in one transaction.
	 */
	public function archive_failed_job( JobDTO $job ) : bool {
		$id = (int) $job->get( JobDTO::KEY_ID );

		if ( $id < 1 ) {
			return false;
		}

		$row = $this->dto_to_row( $job );

		try {
			return (bool) $this->db->transactional(
				function () use ( $id, $row ) : bool {
					$archived = $this->db->insert(
						$this->failed_table,
						[
							'job_id'        => $id,
							'job_class'     => $row['job_class'],
							'queue'         => $row['queue'],
							'priority'      => $row['priority'],
							'payload'       => $row['payload'],
							'attempts'      => $row['attempts'],
							'max_attempts'  => $row['max_attempts'],
							'created_at'    => $row['created_at'],
							'started_at'    => $row['started_at'],
							'completed_at'  => $row['completed_at'],
							'result'        => $row['result'],
							'error_message' => $row['error_message'],
							'failed_at'     => $this->now(),
						]
					);

					if ( false === $archived ) {
						throw new StorageException(
							sprintf( 'DatabaseJobStorageAdapter: failed to archive job %d. DB error: %s', $id, $this->db->get_last_error() ?? 'unknown' )
						);
					}

					if ( false === $this->db->delete( $this->jobs_table, [ 'id' => $id ] ) ) {
						throw new StorageException(
							sprintf( 'DatabaseJobStorageAdapter: failed to remove archived job %d. DB error: %s', $id, $this->db->get_last_error() ?? 'unknown' )
						);
					}

					return true;
				}
			);
		} catch ( StorageException ) {
			// The transaction was rolled back: the job is still in the queue.
			return false;
		}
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
		$sql = $this->query()
			->select( '*' )->from( $this->jobs_table )
			->where( 'id', '=', $id )
			->limit( 1 );

		$row = $this->db->get_row( $sql->build(), $sql->get_bindings() );

		return is_array( $row ) && [] !== $row ? $this->row_to_dto( $row ) : null;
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
		$sql = $this->filtered( $this->query()->select( '*' )->from( $this->jobs_table ), $queue, $status, $job_class )
			->order_by( 'created_at', 'ASC' )
			->order_by( 'id', 'ASC' )
			->limit( max( 0, $limit ) )
			->offset( $this->paginate_offset( $page, $limit ) );

		$rows = $this->db->get_results( $sql->build(), $sql->get_bindings() );

		return array_map( [ $this, 'row_to_dto' ], is_array( $rows ) ? $rows : [] );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_failed_jobs( int $page, int $limit, ?string $queue = null, ?string $job_class = null ) : array {
		$sql = $this->filtered( $this->query()->select( '*' )->from( $this->failed_table ), $queue, null, $job_class )
			->order_by( 'failed_at', 'DESC' )
			->order_by( 'id', 'DESC' )
			->limit( max( 0, $limit ) )
			->offset( $this->paginate_offset( $page, $limit ) );

		$rows = $this->db->get_results( $sql->build(), $sql->get_bindings() );

		return array_map( [ $this, 'failed_row_to_dto' ], is_array( $rows ) ? $rows : [] );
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
		return $this->count_jobs( $queue, $status );
	}

	/**
	 * {@inheritdoc}
	 */
	public function count_jobs( ?string $queue = null, ?string $status = null, ?string $job_class = null ) : int {
		$sql = $this->filtered( $this->query()->select( 'COUNT(*)' )->from( $this->jobs_table ), $queue, $status, $job_class );

		return (int) $this->db->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * {@inheritdoc}
	 */
	public function count_failed_jobs( ?string $queue = null, ?string $job_class = null ) : int {
		$sql = $this->filtered( $this->query()->select( 'COUNT(*)' )->from( $this->failed_table ), $queue, null, $job_class );

		return (int) $this->db->get_var( $sql->build(), $sql->get_bindings() );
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
		$sql = $this->query()
			->select( '*' )->from( $this->jobs_table )
			->where( 'status', '=', JobDTO::STATUS_RUNNING )
			->where( 'started_at', '<=', $this->now( -$timeout_seconds ) );

		$stale_jobs = $this->db->get_results( $sql->build(), $sql->get_bindings() );
		$released   = 0;

		foreach ( is_array( $stale_jobs ) ? $stale_jobs : [] as $row ) {
			$job = $this->row_to_dto( $row );

			if ( $job->has_exceeded_max_attempts() ) {
				$this->archive_failed_job(
					$job->set( JobDTO::KEY_ERROR_MESSAGE, 'Worker timeout — max attempts exceeded.' )
						->set( JobDTO::KEY_STATUS, JobDTO::STATUS_FAILED )
				);

				++$released;
				continue;
			}

			// Only if no worker finished it in the meantime.
			$update = $this->query()
				->update( $this->jobs_table )
				->set( [ 'status' => JobDTO::STATUS_RETRYING ] )
				->where( 'id', '=', (int) $row['id'] )
				->where( 'status', '=', JobDTO::STATUS_RUNNING );

			$released += (int) $this->db->execute( $update->build(), $update->get_bindings() );
		}

		return $released;
	}

	/**
	 * {@inheritdoc}
	 */
	public function purge_completed_jobs( int $older_than_days = 7 ) : int {
		$sql = $this->query()
			->delete( $this->jobs_table )
			->where( 'status', '=', JobDTO::STATUS_COMPLETED )
			->where( 'completed_at', '<=', $this->now( -$older_than_days * 86400 ) );

		return (int) $this->db->execute( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * {@inheritdoc}
	 */
	public function purge_failed_jobs( int $older_than_days = 30 ) : int {
		$sql = $this->query()
			->delete( $this->failed_table )
			->where( 'failed_at', '<=', $this->now( -$older_than_days * 86400 ) );

		return (int) $this->db->execute( $sql->build(), $sql->get_bindings() );
	}

	/*
	|----------
	| Identity
	|----------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function get_adapter_id() : string {
		return 'database';
	}

	/*
	|----------------------
	| Row ↔ DTO mapping
	|----------------------
	*/

	/**
	 * Hydrate a JobDTO from a raw database row.
	 *
	 * @param array<string, mixed> $row Raw associative row from the DB.
	 * @return JobDTO
	 */
	private function row_to_dto( array $row ) : JobDTO {
		return new JobDTO(
			[
				JobDTO::KEY_ID            => (int) $row['id'],
				JobDTO::KEY_JOB_CLASS     => (string) $row['job_class'],
				JobDTO::KEY_QUEUE         => (string) $row['queue'],
				JobDTO::KEY_PRIORITY      => (int) $row['priority'],
				JobDTO::KEY_STATUS        => (string) $row['status'],
				JobDTO::KEY_PAYLOAD       => $this->decode_payload( $row['payload'] ?? null ),
				JobDTO::KEY_ATTEMPTS      => (int) $row['attempts'],
				JobDTO::KEY_MAX_ATTEMPTS  => (int) $row['max_attempts'],
				JobDTO::KEY_AVAILABLE_AT  => (string) $row['available_at'],
				JobDTO::KEY_CREATED_AT    => (string) $row['created_at'],
				JobDTO::KEY_STARTED_AT    => ! empty( $row['started_at'] ) ? (string) $row['started_at'] : null,
				JobDTO::KEY_COMPLETED_AT  => ! empty( $row['completed_at'] ) ? (string) $row['completed_at'] : null,
				JobDTO::KEY_RESULT        => $this->decode_result( $row['result'] ?? null ),
				JobDTO::KEY_ERROR_MESSAGE => isset( $row['error_message'] ) && '' !== $row['error_message'] ? (string) $row['error_message'] : null,
			]
		);
	}

	/**
	 * Hydrate a JobDTO from a raw archive row.
	 *
	 * The DTO's ID is the original job's ID (job_id), not the archive
	 * row's own ID, and available_at, which means nothing once a job has
	 * failed, holds failed_at.
	 *
	 * @param array<string, mixed> $row Raw associative row from the DB.
	 * @return JobDTO
	 */
	private function failed_row_to_dto( array $row ) : JobDTO {
		$row['id']           = $row['job_id'];
		$row['status']       = JobDTO::STATUS_FAILED;
		$row['available_at'] = $row['failed_at'];

		return $this->row_to_dto( $row );
	}

	/**
	 * Flatten a JobDTO into a row for insert/update: dates as UTC
	 * "Y-m-d H:i:s" strings, payload and result as JSON.
	 *
	 * @param JobDTO $job
	 * @return array<string, mixed>
	 * @throws StorageException When the payload or result cannot be encoded.
	 */
	private function dto_to_row( JobDTO $job ) : array {
		$data = $job->to_array();

		try {
			$data['payload'] = json_encode( $data['payload'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
			$data['result']  = null === $data['result']
				? null
				: json_encode( $data['result'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		} catch ( JsonException $e ) {
			throw new StorageException( 'DatabaseJobStorageAdapter: a job payload or result cannot be stored as JSON: ' . $e->getMessage(), 0, $e );
		}

		return $data;
	}

	/**
	 * Decode a JSON payload column; anything that is not a JSON object or
	 * array reads as an empty payload.
	 *
	 * @param mixed $raw
	 * @return array<mixed>
	 */
	private function decode_payload( mixed $raw ) : array {
		if ( null === $raw || '' === $raw ) {
			return [];
		}

		$decoded = json_decode( (string) $raw, true );

		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Decode a JSON result column; any JSON value is a valid result.
	 *
	 * @param mixed $raw
	 * @return mixed
	 */
	private function decode_result( mixed $raw ) : mixed {
		if ( null === $raw || '' === $raw ) {
			return null;
		}

		return json_decode( (string) $raw, true );
	}

	/*
	|---------
	| Helpers
	|---------
	*/

	/**
	 * Add the optional filters to a query.
	 *
	 * @template T of object
	 * @param T           $sql
	 * @param string|null $queue
	 * @param string|null $status
	 * @param string|null $job_class
	 * @return T
	 */
	private function filtered( object $sql, ?string $queue, ?string $status, ?string $job_class ) : object {
		null !== $queue && $sql->where( 'queue', '=', $queue );
		null !== $status && $sql->where( 'status', '=', $status );
		null !== $job_class && $sql->where( 'job_class', '=', $job_class );

		return $sql;
	}

	/**
	 * Create one table.
	 *
	 * @param Table $table
	 * @return bool
	 */
	private function create_table( Table $table ) : bool {
		$sql = $this->query()
			->create_table( $table->get_name() )
			->add_columns( $table->get_columns() )
			->add_constraints( $table->get_constraints() )
			->build();

		return (bool) $this->db->exec( rtrim( $sql . ' ' . $this->db->get_charset_collate() ) );
	}

	/**
	 * Convert a 1-indexed page number and page size into a SQL OFFSET.
	 *
	 * @param int $page  1-indexed page number; values below 1 count as 1.
	 * @param int $limit Records per page.
	 * @return int
	 */
	private function paginate_offset( int $page, int $limit ) : int {
		return ( max( 1, $page ) - 1 ) * max( 0, $limit );
	}

	/**
	 * The current UTC time as stored, optionally shifted.
	 *
	 * @param int $offset_seconds Seconds to add (negative for the past).
	 * @return string
	 */
	private function now( int $offset_seconds = 0 ) : string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset_seconds );
	}

	/**
	 * Start building a query for this database.
	 *
	 * @return SQLBuilder
	 */
	private function query() : SQLBuilder {
		return new SQLBuilder( $this->db->get_driver() );
	}
}
