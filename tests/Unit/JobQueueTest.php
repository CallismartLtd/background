<?php
/**
 * JobQueue: push, completion, retries and their delays.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\JobQueue;
use Callismart\Background\Queue\QueueAwareTrait;
use Callismart\Background\Queue\Storage\InMemoryJobStorageAdapter;
use Callismart\Background\Tests\Fixtures\RecordingJob;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class JobQueueTest extends TestCase {

	private InMemoryJobStorageAdapter $adapter;

	protected function setUp() : void {
		$this->adapter = new InMemoryJobStorageAdapter();
	}

	public function test_push_stores_the_job() : void {
		$queue = new JobQueue( $this->adapter );
		$job   = $queue->push( RecordingJob::class, [ 'a' => 1 ], JobDTO::QUEUE_CRITICAL, 2 );

		$found = $queue->find_job( $job->get( JobDTO::KEY_ID ) );

		$this->assertSame( [ 'a' => 1 ], $found->get( JobDTO::KEY_PAYLOAD ) );
		$this->assertSame( JobDTO::QUEUE_CRITICAL, $found->get( JobDTO::KEY_QUEUE ) );
		$this->assertSame( 'memory', $queue->get_adapter_id() );
		$this->assertSame( $this->adapter, $queue->get_adapter() );
	}

	public function test_completion_stores_the_result_without_changing_the_given_job() : void {
		$queue   = new JobQueue( $this->adapter );
		$queue->push( RecordingJob::class );
		$claimed = $queue->claim_next_job();

		$done = $queue->record_job_completed( $claimed, [ 'sent' => 3 ] );

		$this->assertSame( JobDTO::STATUS_RUNNING, $claimed->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( JobDTO::STATUS_COMPLETED, $done->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( [ 'sent' => 3 ], $queue->find_job( $done->get( JobDTO::KEY_ID ) )->get( JobDTO::KEY_RESULT ) );
	}

	public function test_a_failure_retries_at_once_by_default() : void {
		$queue = new JobQueue( $this->adapter );
		$queue->push( RecordingJob::class );

		$failed = $queue->record_job_failed( $queue->claim_next_job(), 'boom' );

		$this->assertSame( JobDTO::STATUS_RETRYING, $failed->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( 'boom', $failed->get( JobDTO::KEY_ERROR_MESSAGE ) );
		$this->assertNotNull( $queue->claim_next_job() );
	}

	public function test_a_retry_delay_holds_the_job_back() : void {
		$queue = new JobQueue( $this->adapter, 60 );
		$queue->push( RecordingJob::class );

		$failed = $queue->record_job_failed( $queue->claim_next_job(), 'boom' );

		$this->assertEqualsWithDelta( time() + 60, $failed->get( JobDTO::KEY_AVAILABLE_AT )->getTimestamp(), 2 );
		$this->assertNull( $queue->claim_next_job() );
	}

	public function test_a_backoff_callback_gets_the_attempts() : void {
		$seen  = [];
		$queue = new JobQueue(
			$this->adapter,
			function ( JobDTO $job ) use ( &$seen ) : int {
				$seen[] = $job->get( JobDTO::KEY_ATTEMPTS );
				return 0;
			}
		);
		$queue->push( RecordingJob::class, max_attempts: 5 );

		$queue->record_job_failed( $queue->claim_next_job(), 'one' );
		$queue->record_job_failed( $queue->claim_next_job(), 'two' );

		$this->assertSame( [ 1, 2 ], $seen );
	}

	public function test_the_last_attempt_archives_the_job() : void {
		$queue = new JobQueue( $this->adapter );
		$queue->push( RecordingJob::class, max_attempts: 1 );

		$failed = $queue->record_job_failed( $queue->claim_next_job(), 'boom' );

		$this->assertSame( JobDTO::STATUS_FAILED, $failed->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( 0, $queue->count_jobs() );
		$this->assertSame( 1, $queue->count_failed_jobs() );
		$this->assertSame( 'boom', $queue->get_failed_jobs()[0]->get( JobDTO::KEY_ERROR_MESSAGE ) );
	}

	public function test_a_negative_retry_delay_is_refused() : void {
		$this->expectException( InvalidArgumentException::class );

		new JobQueue( $this->adapter, -1 );
	}

	public function test_the_trait_dispatches_on_a_queue_and_with_a_delay() : void {
		$queue  = new JobQueue( $this->adapter );
		$object = new class( $queue ) {
			use QueueAwareTrait;

			public function __construct( JobQueue $queue ) {
				$this->job_queue = $queue;
			}

			public function go() : void {
				$this->dispatch_job( RecordingJob::class );
				$this->dispatch_job_on_queue( RecordingJob::class, [], JobDTO::QUEUE_LOW );
				$this->dispatch_job_delayed( RecordingJob::class, [], 300 );
			}
		};

		$object->go();

		$this->assertSame( 3, $queue->count_jobs() );
		$this->assertSame( 1, $queue->count_jobs( JobDTO::QUEUE_LOW ) );
		$this->assertNotNull( $queue->claim_next_job() );
		$this->assertNotNull( $queue->claim_next_job() );
		$this->assertNull( $queue->claim_next_job() );
	}
}
