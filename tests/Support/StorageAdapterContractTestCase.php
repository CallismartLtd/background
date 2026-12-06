<?php
/**
 * The storage contract, as tests every adapter must pass.
 *
 * Extend this class, return a fresh, empty adapter from create_adapter(),
 * and the whole contract runs against it. To also run the concurrency
 * test, return PHP code that builds the same storage in another process
 * from child_adapter_code().
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Support;

use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\Storage\JobStorageAdapterInterface;
use Callismart\Background\Tests\Fixtures\OtherJob;
use Callismart\Background\Tests\Fixtures\RecordingJob;
use PHPUnit\Framework\TestCase;
use RuntimeException;

abstract class StorageAdapterContractTestCase extends TestCase {

	protected JobStorageAdapterInterface $adapter;

	/**
	 * A fresh adapter over empty storage.
	 */
	abstract protected function create_adapter() : JobStorageAdapterInterface;

	/**
	 * PHP code (without "<?php") that returns the same storage as
	 * create_adapter() in another process, or null to skip the
	 * concurrency test. The Composer autoloader is already loaded.
	 */
	protected function child_adapter_code() : ?string {
		return null;
	}

	protected function setUp() : void {
		$this->adapter = $this->create_adapter();
	}

	/**
	 * Make a job; extra fields override the defaults.
	 *
	 * @param array<string, mixed> $fields
	 */
	protected function job( array $fields = [] ) : JobDTO {
		return new JobDTO( $fields + [ JobDTO::KEY_JOB_CLASS => RecordingJob::class ] );
	}

	/**
	 * An array with its string keys sorted, recursively: JSON storage
	 * such as PostgreSQL's jsonb does not keep the order of object keys.
	 *
	 * @param array<mixed> $value
	 * @return array<mixed>
	 */
	protected static function sorted( array $value ) : array {
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = self::sorted( $item );
			}
		}

		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}

		return $value;
	}

	protected function ago( int $seconds ) : string {
		return gmdate( 'Y-m-d H:i:s', time() - $seconds );
	}

	/*
	|---------
	| Enqueue
	|---------
	*/

	public function test_enqueue_assigns_increasing_ids_and_returns_a_copy() : void {
		$original = $this->job();
		$first    = $this->adapter->enqueue( $original );
		$second   = $this->adapter->enqueue( $this->job() );

		$this->assertNull( $original->get( JobDTO::KEY_ID ), 'the given job is not changed' );
		$this->assertGreaterThan( 0, $first->get( JobDTO::KEY_ID ) );
		$this->assertGreaterThan( $first->get( JobDTO::KEY_ID ), $second->get( JobDTO::KEY_ID ) );
	}

	public function test_an_id_on_the_job_is_ignored() : void {
		$stored = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_ID => 999 ] ) );
		$again  = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_ID => 999 ] ) );

		$this->assertNotSame( $stored->get( JobDTO::KEY_ID ), $again->get( JobDTO::KEY_ID ) );
	}

	public function test_a_job_reads_back_with_every_field() : void {
		$job = $this->job(
			[
				JobDTO::KEY_QUEUE        => JobDTO::QUEUE_LOW,
				JobDTO::KEY_PRIORITY     => 3,
				JobDTO::KEY_MAX_ATTEMPTS => 7,
				JobDTO::KEY_PAYLOAD      => [ 'user' => 42, 'tags' => [ 'a', 'b' ], 'nested' => [ 'x' => [ 'y' => 1.5 ] ], 'text' => 'Ünïcødé / "quotes"' ],
				JobDTO::KEY_AVAILABLE_AT => '2026-01-02 03:04:05',
				JobDTO::KEY_CREATED_AT   => '2026-01-01 00:00:00',
			]
		);

		$id   = $this->adapter->enqueue( $job )->get( JobDTO::KEY_ID );
		$read = $this->adapter->get_job_by_id( $id );

		$this->assertNotNull( $read );
		$this->assertSame( $id, $read->get( JobDTO::KEY_ID ) );
		$this->assertSame( RecordingJob::class, $read->get_job_class() );
		$this->assertSame( JobDTO::QUEUE_LOW, $read->get( JobDTO::KEY_QUEUE ) );
		$this->assertSame( 3, $read->get( JobDTO::KEY_PRIORITY ) );
		$this->assertSame( JobDTO::STATUS_PENDING, $read->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( 0, $read->get( JobDTO::KEY_ATTEMPTS ) );
		$this->assertSame( 7, $read->get( JobDTO::KEY_MAX_ATTEMPTS ) );
		$this->assertSame( self::sorted( $job->get( JobDTO::KEY_PAYLOAD ) ), self::sorted( $read->get( JobDTO::KEY_PAYLOAD ) ), 'key order may change (PostgreSQL jsonb)' );
		$this->assertSame( '2026-01-02 03:04:05', $read->to_array()['available_at'] );
		$this->assertSame( '2026-01-01 00:00:00', $read->to_array()['created_at'] );
		$this->assertNull( $read->get( JobDTO::KEY_STARTED_AT ) );
		$this->assertNull( $read->get( JobDTO::KEY_COMPLETED_AT ) );
		$this->assertNull( $read->get( JobDTO::KEY_RESULT ) );
		$this->assertNull( $read->get( JobDTO::KEY_ERROR_MESSAGE ) );
	}

	public function test_an_unknown_id_reads_as_null() : void {
		$this->assertNull( $this->adapter->get_job_by_id( 12345 ) );
	}

	/*
	|---------
	| Dequeue
	|---------
	*/

	public function test_an_empty_queue_has_nothing_to_claim() : void {
		$this->assertNull( $this->adapter->dequeue() );
	}

	public function test_dequeue_claims_the_job() : void {
		$id = $this->adapter->enqueue( $this->job() )->get( JobDTO::KEY_ID );

		$claimed = $this->adapter->dequeue();

		$this->assertNotNull( $claimed );
		$this->assertSame( $id, $claimed->get( JobDTO::KEY_ID ) );
		$this->assertSame( JobDTO::STATUS_RUNNING, $claimed->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( 1, $claimed->get( JobDTO::KEY_ATTEMPTS ) );
		$this->assertNotNull( $claimed->get( JobDTO::KEY_STARTED_AT ) );
		$this->assertLessThanOrEqual( 2, abs( time() - $claimed->get( JobDTO::KEY_STARTED_AT )->getTimestamp() ) );

		$stored = $this->adapter->get_job_by_id( $id );
		$this->assertSame( JobDTO::STATUS_RUNNING, $stored->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( 1, $stored->get( JobDTO::KEY_ATTEMPTS ) );

		$this->assertNull( $this->adapter->dequeue(), 'a claimed job is not claimed again' );
	}

	public function test_dequeue_order_is_queue_then_priority_then_availability_then_id() : void {
		$ids = [];

		$add = function ( string $name, string $queue, int $priority, int $age ) use ( &$ids ) : void {
			$ids[ $name ] = $this->adapter->enqueue(
				$this->job( [ JobDTO::KEY_QUEUE => $queue, JobDTO::KEY_PRIORITY => $priority, JobDTO::KEY_AVAILABLE_AT => $this->ago( $age ) ] )
			)->get( JobDTO::KEY_ID );
		};

		$add( 'low', JobDTO::QUEUE_LOW, 1, 500 );
		$add( 'default-p5-new', JobDTO::QUEUE_DEFAULT, 5, 10 );
		$add( 'default-p5-old', JobDTO::QUEUE_DEFAULT, 5, 100 );
		$add( 'default-p1', JobDTO::QUEUE_DEFAULT, 1, 5 );
		$add( 'critical-p9', JobDTO::QUEUE_CRITICAL, 9, 1 );
		$add( 'default-p5-new-second', JobDTO::QUEUE_DEFAULT, 5, 10 );

		$order = [];

		while ( null !== ( $job = $this->adapter->dequeue() ) ) {
			$order[] = array_search( $job->get( JobDTO::KEY_ID ), $ids, true );
		}

		$this->assertSame(
			[ 'critical-p9', 'default-p1', 'default-p5-old', 'default-p5-new', 'default-p5-new-second', 'low' ],
			$order
		);
	}

	public function test_a_job_is_not_claimed_before_it_is_available() : void {
		$this->adapter->enqueue( $this->job( [ JobDTO::KEY_AVAILABLE_AT => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ] ) );

		$this->assertNull( $this->adapter->dequeue() );
	}

	public function test_dequeue_can_be_limited_to_one_queue() : void {
		$this->adapter->enqueue( $this->job( [ JobDTO::KEY_QUEUE => JobDTO::QUEUE_CRITICAL ] ) );
		$low = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_QUEUE => JobDTO::QUEUE_LOW ] ) );

		$this->assertSame( $low->get( JobDTO::KEY_ID ), $this->adapter->dequeue( JobDTO::QUEUE_LOW )?->get( JobDTO::KEY_ID ) );
		$this->assertNull( $this->adapter->dequeue( JobDTO::QUEUE_LOW ) );
		$this->assertNull( $this->adapter->dequeue( JobDTO::QUEUE_DEFAULT ) );
	}

	public function test_retrying_jobs_are_claimed_and_finished_jobs_are_not() : void {
		$retrying  = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_STATUS => JobDTO::STATUS_RETRYING, JobDTO::KEY_ATTEMPTS => 1 ] ) );
		$completed = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_STATUS => JobDTO::STATUS_COMPLETED ] ) );
		$running   = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_STATUS => JobDTO::STATUS_RUNNING ] ) );

		$claimed = $this->adapter->dequeue();

		$this->assertSame( $retrying->get( JobDTO::KEY_ID ), $claimed?->get( JobDTO::KEY_ID ) );
		$this->assertSame( 2, $claimed->get( JobDTO::KEY_ATTEMPTS ) );
		$this->assertNull( $this->adapter->dequeue() );
		$this->assertSame( JobDTO::STATUS_COMPLETED, $this->adapter->get_job_by_id( $completed->get( JobDTO::KEY_ID ) )->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( JobDTO::STATUS_RUNNING, $this->adapter->get_job_by_id( $running->get( JobDTO::KEY_ID ) )->get( JobDTO::KEY_STATUS ) );
	}

	/*
	|--------
	| Update
	|--------
	*/

	public function test_update_writes_every_field_but_the_creation_date() : void {
		$job = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_CREATED_AT => '2026-01-01 00:00:00' ] ) );

		$changed = $job
			->with( JobDTO::KEY_STATUS, JobDTO::STATUS_COMPLETED )
			->set( JobDTO::KEY_RESULT, [ 'sent' => 3 ] )
			->set( JobDTO::KEY_COMPLETED_AT, '2026-02-03 04:05:06' )
			->set( JobDTO::KEY_ERROR_MESSAGE, 'earlier failure' )
			->set( JobDTO::KEY_PRIORITY, 9 )
			->set( JobDTO::KEY_CREATED_AT, '2030-01-01 00:00:00' );

		$returned = $this->adapter->update_job( $changed );
		$read     = $this->adapter->get_job_by_id( $job->get( JobDTO::KEY_ID ) );

		$this->assertSame( JobDTO::STATUS_COMPLETED, $returned->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( JobDTO::STATUS_COMPLETED, $read->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( [ 'sent' => 3 ], $read->get( JobDTO::KEY_RESULT ) );
		$this->assertSame( '2026-02-03 04:05:06', $read->to_array()['completed_at'] );
		$this->assertSame( 'earlier failure', $read->get( JobDTO::KEY_ERROR_MESSAGE ) );
		$this->assertSame( 9, $read->get( JobDTO::KEY_PRIORITY ) );
		$this->assertSame( '2026-01-01 00:00:00', $read->to_array()['created_at'] );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function results() : array {
		return [
			'array'   => [ [ 'a' => 1, 'b' => [ true, null, 'x' ] ] ],
			'list'    => [ [ 1, 2, 3 ] ],
			'integer' => [ 42 ],
			'float'   => [ 1.5 ],
			'string'  => [ 'done' ],
			'true'    => [ true ],
			'false'   => [ false ],
			'null'    => [ null ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'results' )]
	public function test_a_result_of_any_json_type_reads_back( mixed $result ) : void {
		$job = $this->adapter->enqueue( $this->job() );

		$this->adapter->update_job( $job->with( JobDTO::KEY_RESULT, $result ) );

		$read = $this->adapter->get_job_by_id( $job->get( JobDTO::KEY_ID ) )->get( JobDTO::KEY_RESULT );

		$this->assertSame( is_array( $result ) ? self::sorted( $result ) : $result, is_array( $read ) ? self::sorted( $read ) : $read );
	}

	public function test_update_needs_an_id() : void {
		$this->expectException( RuntimeException::class );

		$this->adapter->update_job( $this->job() );
	}

	public function test_update_does_not_bring_back_a_removed_job() : void {
		$job = $this->adapter->enqueue( $this->job() );
		$this->adapter->remove_job( $job );

		$this->adapter->update_job( $job->with( JobDTO::KEY_STATUS, JobDTO::STATUS_COMPLETED ) );

		$this->assertNull( $this->adapter->get_job_by_id( $job->get( JobDTO::KEY_ID ) ) );
		$this->assertSame( 0, $this->adapter->count_jobs() );
	}

	/*
	|--------
	| Remove
	|--------
	*/

	public function test_remove_reports_whether_the_job_was_there() : void {
		$job = $this->adapter->enqueue( $this->job() );

		$this->assertTrue( $this->adapter->remove_job( $job ) );
		$this->assertFalse( $this->adapter->remove_job( $job ) );
		$this->assertFalse( $this->adapter->remove_job( $this->job() ), 'a job without an ID' );
		$this->assertNull( $this->adapter->get_job_by_id( $job->get( JobDTO::KEY_ID ) ) );
	}

	/*
	|---------
	| Archive
	|---------
	*/

	public function test_archiving_moves_the_job_to_the_failed_archive() : void {
		$job = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_QUEUE => JobDTO::QUEUE_LOW, JobDTO::KEY_PAYLOAD => [ 'n' => 1 ] ] ) );
		$job = $this->adapter->dequeue();

		$failed = $job
			->with( JobDTO::KEY_ERROR_MESSAGE, 'boom' )
			->set( JobDTO::KEY_STATUS, JobDTO::STATUS_FAILED )
			->set( JobDTO::KEY_RESULT, [ 'partial' => true ] );

		$this->assertTrue( $this->adapter->archive_failed_job( $failed ) );

		$this->assertNull( $this->adapter->get_job_by_id( $job->get( JobDTO::KEY_ID ) ) );
		$this->assertSame( 0, $this->adapter->count_jobs() );
		$this->assertSame( 1, $this->adapter->count_failed_jobs() );

		$archived = $this->adapter->get_failed_jobs( 1, 10 );

		$this->assertCount( 1, $archived );
		$this->assertSame( $job->get( JobDTO::KEY_ID ), $archived[0]->get( JobDTO::KEY_ID ), 'the original ID' );
		$this->assertSame( JobDTO::STATUS_FAILED, $archived[0]->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( 'boom', $archived[0]->get( JobDTO::KEY_ERROR_MESSAGE ) );
		$this->assertSame( 1, $archived[0]->get( JobDTO::KEY_ATTEMPTS ) );
		$this->assertSame( JobDTO::QUEUE_LOW, $archived[0]->get( JobDTO::KEY_QUEUE ) );
		$this->assertSame( [ 'n' => 1 ], $archived[0]->get( JobDTO::KEY_PAYLOAD ) );
		$this->assertSame( [ 'partial' => true ], $archived[0]->get( JobDTO::KEY_RESULT ) );
		$this->assertNotNull( $archived[0]->get( JobDTO::KEY_STARTED_AT ) );
		$this->assertLessThanOrEqual( 2, abs( time() - $archived[0]->get( JobDTO::KEY_AVAILABLE_AT )->getTimestamp() ), 'available_at holds failed_at' );
	}

	public function test_archiving_needs_an_id() : void {
		$this->assertFalse( $this->adapter->archive_failed_job( $this->job() ) );
		$this->assertSame( 0, $this->adapter->count_failed_jobs() );
	}

	public function test_the_archive_lists_newest_first_and_filters() : void {
		$first  = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_QUEUE => JobDTO::QUEUE_LOW ] ) );
		$second = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_JOB_CLASS => OtherJob::class ] ) );
		$third  = $this->adapter->enqueue( $this->job() );

		foreach ( [ $first, $second, $third ] as $job ) {
			$this->adapter->archive_failed_job( $job->with( JobDTO::KEY_ERROR_MESSAGE, 'x' ) );
		}

		$ids = static fn ( array $jobs ) : array => array_map( static fn ( JobDTO $job ) : int => $job->get( JobDTO::KEY_ID ), $jobs );

		$this->assertSame( [ $third->get( JobDTO::KEY_ID ), $second->get( JobDTO::KEY_ID ), $first->get( JobDTO::KEY_ID ) ], $ids( $this->adapter->get_failed_jobs( 1, 10 ) ) );
		$this->assertSame( [ $second->get( JobDTO::KEY_ID ) ], $ids( $this->adapter->get_failed_jobs( 2, 1 ) ) );
		$this->assertSame( [ $first->get( JobDTO::KEY_ID ) ], $ids( $this->adapter->get_failed_jobs( 1, 10, JobDTO::QUEUE_LOW ) ) );
		$this->assertSame( [ $second->get( JobDTO::KEY_ID ) ], $ids( $this->adapter->get_failed_jobs( 1, 10, null, OtherJob::class ) ) );
		$this->assertSame( 3, $this->adapter->count_failed_jobs() );
		$this->assertSame( 1, $this->adapter->count_failed_jobs( JobDTO::QUEUE_LOW ) );
		$this->assertSame( 2, $this->adapter->count_failed_jobs( null, RecordingJob::class ) );
		$this->assertSame( 1, $this->adapter->count_failed_jobs( JobDTO::QUEUE_DEFAULT, RecordingJob::class ) );
	}

	/*
	|----------------------
	| Listing and counting
	|----------------------
	*/

	public function test_listing_filters_orders_and_pages() : void {
		$a = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_CREATED_AT => $this->ago( 300 ) ] ) );
		$b = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_CREATED_AT => $this->ago( 400 ), JobDTO::KEY_QUEUE => JobDTO::QUEUE_LOW ] ) );
		$c = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_CREATED_AT => $this->ago( 300 ), JobDTO::KEY_JOB_CLASS => OtherJob::class ] ) );
		$d = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_CREATED_AT => $this->ago( 100 ), JobDTO::KEY_STATUS => JobDTO::STATUS_COMPLETED ] ) );

		$ids = static fn ( array $jobs ) : array => array_map( static fn ( JobDTO $job ) : int => $job->get( JobDTO::KEY_ID ), $jobs );
		$id  = static fn ( JobDTO $job ) : int => $job->get( JobDTO::KEY_ID );

		$this->assertSame( [ $id( $b ), $id( $a ), $id( $c ), $id( $d ) ], $ids( $this->adapter->get_jobs( 1, 10 ) ), 'oldest first, then by ID' );
		$this->assertSame( [ $id( $a ), $id( $c ) ], array_merge( $ids( $this->adapter->get_jobs( 2, 1 ) ), $ids( $this->adapter->get_jobs( 3, 1 ) ) ) );
		$this->assertSame( [], $this->adapter->get_jobs( 5, 1 ) );
		$this->assertSame( [ $id( $b ) ], $ids( $this->adapter->get_jobs( 0, 1 ) ), 'page 0 counts as page 1' );
		$this->assertSame( [ $id( $b ) ], $ids( $this->adapter->get_jobs( 1, 10, JobDTO::QUEUE_LOW ) ) );
		$this->assertSame( [ $id( $d ) ], $ids( $this->adapter->get_jobs( 1, 10, null, JobDTO::STATUS_COMPLETED ) ) );
		$this->assertSame( [ $id( $c ) ], $ids( $this->adapter->get_jobs( 1, 10, null, null, OtherJob::class ) ) );
		$this->assertSame( [ $id( $a ) ], $ids( $this->adapter->get_jobs( 1, 10, JobDTO::QUEUE_DEFAULT, JobDTO::STATUS_PENDING, RecordingJob::class ) ) );
		$this->assertSame( [ $id( $b ), $id( $a ), $id( $c ) ], $ids( $this->adapter->get_jobs_by_status( 1, 10, JobDTO::STATUS_PENDING ) ) );
		$this->assertSame( [ $id( $b ) ], $ids( $this->adapter->get_jobs_by_status( 1, 10, JobDTO::STATUS_PENDING, JobDTO::QUEUE_LOW ) ) );

		$this->assertSame( 4, $this->adapter->count_jobs() );
		$this->assertSame( 1, $this->adapter->count_jobs( JobDTO::QUEUE_LOW ) );
		$this->assertSame( 3, $this->adapter->count_jobs( null, JobDTO::STATUS_PENDING ) );
		$this->assertSame( 1, $this->adapter->count_jobs( null, null, OtherJob::class ) );
		$this->assertSame( 2, $this->adapter->count_jobs( JobDTO::QUEUE_DEFAULT, JobDTO::STATUS_PENDING ) );
		$this->assertSame( 3, $this->adapter->count_jobs_by_status( JobDTO::STATUS_PENDING ) );
		$this->assertSame( 2, $this->adapter->count_jobs_by_status( JobDTO::STATUS_PENDING, JobDTO::QUEUE_DEFAULT ) );
		$this->assertSame( 0, $this->adapter->count_jobs_by_status( JobDTO::STATUS_RUNNING ) );
	}

	/*
	|-------------
	| Maintenance
	|-------------
	*/

	public function test_stale_running_jobs_are_released_or_archived() : void {
		$retry = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_MAX_ATTEMPTS => 3 ] ) );
		$spent = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_MAX_ATTEMPTS => 1 ] ) );
		$fresh = $this->adapter->enqueue( $this->job() );

		foreach ( [ $retry, $spent, $fresh ] as $ignored ) {
			$this->adapter->dequeue();
		}

		// Backdate two of the claims.
		foreach ( [ $retry, $spent ] as $job ) {
			$running = $this->adapter->get_job_by_id( $job->get( JobDTO::KEY_ID ) );
			$this->adapter->update_job( $running->with( JobDTO::KEY_STARTED_AT, $this->ago( 600 ) ) );
		}

		$this->assertSame( 2, $this->adapter->release_stale_running_jobs( 300 ) );

		$this->assertSame( JobDTO::STATUS_RETRYING, $this->adapter->get_job_by_id( $retry->get( JobDTO::KEY_ID ) )->get( JobDTO::KEY_STATUS ) );
		$this->assertNull( $this->adapter->get_job_by_id( $spent->get( JobDTO::KEY_ID ) ) );
		$this->assertSame( JobDTO::STATUS_RUNNING, $this->adapter->get_job_by_id( $fresh->get( JobDTO::KEY_ID ) )->get( JobDTO::KEY_STATUS ) );

		$archived = $this->adapter->get_failed_jobs( 1, 10 );
		$this->assertCount( 1, $archived );
		$this->assertSame( $spent->get( JobDTO::KEY_ID ), $archived[0]->get( JobDTO::KEY_ID ) );
		$this->assertSame( 'Worker timeout — max attempts exceeded.', $archived[0]->get( JobDTO::KEY_ERROR_MESSAGE ) );

		$this->assertSame( 0, $this->adapter->release_stale_running_jobs( 300 ) );
		$this->assertSame( $retry->get( JobDTO::KEY_ID ), $this->adapter->dequeue()?->get( JobDTO::KEY_ID ), 'a released job is claimed again' );
	}

	public function test_old_completed_jobs_are_purged() : void {
		$old    = $this->adapter->enqueue( $this->job() );
		$recent = $this->adapter->enqueue( $this->job() );
		$open   = $this->adapter->enqueue( $this->job() );

		$this->adapter->update_job( $old->with( JobDTO::KEY_STATUS, JobDTO::STATUS_COMPLETED )->set( JobDTO::KEY_COMPLETED_AT, $this->ago( 8 * 86400 ) ) );
		$this->adapter->update_job( $recent->with( JobDTO::KEY_STATUS, JobDTO::STATUS_COMPLETED )->set( JobDTO::KEY_COMPLETED_AT, $this->ago( 86400 ) ) );

		$this->assertSame( 1, $this->adapter->purge_completed_jobs( 7 ) );
		$this->assertNull( $this->adapter->get_job_by_id( $old->get( JobDTO::KEY_ID ) ) );
		$this->assertNotNull( $this->adapter->get_job_by_id( $recent->get( JobDTO::KEY_ID ) ) );
		$this->assertNotNull( $this->adapter->get_job_by_id( $open->get( JobDTO::KEY_ID ) ) );

		$this->assertSame( 1, $this->adapter->purge_completed_jobs( 0 ) );
		$this->assertSame( 1, $this->adapter->count_jobs(), 'only the open job is left' );
	}

	public function test_failed_jobs_are_purged_by_age() : void {
		$this->adapter->archive_failed_job( $this->adapter->enqueue( $this->job() ) );
		$this->adapter->archive_failed_job( $this->adapter->enqueue( $this->job() ) );

		$this->assertSame( 0, $this->adapter->purge_failed_jobs( 1 ) );
		$this->assertSame( 2, $this->adapter->purge_failed_jobs( 0 ) );
		$this->assertSame( 0, $this->adapter->count_failed_jobs() );
	}

	public function test_the_adapter_has_an_id() : void {
		$this->assertMatchesRegularExpression( '/^[a-z0-9_-]+$/', $this->adapter->get_adapter_id() );
	}

	/*
	|-------------
	| Concurrency
	|-------------
	*/

	public function test_concurrent_workers_never_claim_the_same_job() : void {
		$code = $this->child_adapter_code();

		if ( null === $code ) {
			$this->markTestSkipped( 'This adapter is not shared between processes.' );
		}

		$jobs = 60;

		for ( $i = 0; $i < $jobs; $i++ ) {
			$this->adapter->enqueue( $this->job( [ JobDTO::KEY_PAYLOAD => [ 'n' => $i ] ] ) );
		}

		$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
		$script   = tempnam( sys_get_temp_dir(), 'bg-worker-' );

		file_put_contents(
			$script,
			'<?php require ' . var_export( $autoload, true ) . ";\n"
			. '$adapter = ( static function () { ' . $code . " } )();\n"
			. 'usleep( 100000 );' . "\n"
			. '$ids = [];' . "\n"
			. 'while ( null !== ( $job = $adapter->dequeue() ) ) { $ids[] = $job->get( "id" ); }' . "\n"
			. 'echo json_encode( $ids );'
		);

		$processes = [];

		for ( $i = 0; $i < 6; $i++ ) {
			$process = proc_open( [ PHP_BINARY, $script ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
			$processes[] = [ $process, $pipes ];
		}

		$claimed = [];
		$errors  = '';

		foreach ( $processes as [ $process, $pipes ] ) {
			$out     = (string) stream_get_contents( $pipes[1] );
			$errors .= (string) stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			proc_close( $process );

			$claimed = array_merge( $claimed, (array) json_decode( $out, true ) );
		}

		unlink( $script );

		$this->assertSame( '', $errors );
		$this->assertCount( $jobs, $claimed, 'every job was claimed' );
		$this->assertCount( $jobs, array_unique( $claimed ), 'no job was claimed twice' );
		$this->assertSame( $jobs, $this->adapter->count_jobs_by_status( JobDTO::STATUS_RUNNING ) );
	}
}
