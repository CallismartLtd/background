<?php
/**
 * QueueWorker: building handlers, failures, limits and stopping.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\JobQueue;
use Callismart\Background\Queue\Storage\InMemoryJobStorageAdapter;
use Callismart\Background\Tests\Fixtures\InjectedJob;
use Callismart\Background\Tests\Fixtures\RecordingJob;
use Callismart\Background\Translation;
use Callismart\Background\Workers\QueueWorker;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;

final class QueueWorkerTest extends TestCase {

	private InMemoryJobStorageAdapter $adapter;
	private JobQueue $queue;

	protected function setUp() : void {
		RecordingJob::$runs = [];
		$this->adapter      = new InMemoryJobStorageAdapter();
		$this->queue        = new JobQueue( $this->adapter );
	}

	protected function tearDown() : void {
		Translation::set_translator( null );
	}

	/**
	 * Store a job directly, bypassing the class check of make().
	 */
	private function store( string $class, array $payload = [], int $max_attempts = 1 ) : JobDTO {
		return $this->adapter->enqueue(
			new JobDTO( [
				JobDTO::KEY_JOB_CLASS    => $class,
				JobDTO::KEY_PAYLOAD      => $payload,
				JobDTO::KEY_MAX_ATTEMPTS => $max_attempts,
			] )
		);
	}

	public function test_it_runs_a_job_and_stores_the_result() : void {
		$job = $this->queue->push( RecordingJob::class, [ 'return' => 'done' ] );

		$this->assertTrue( ( new QueueWorker( $this->queue ) )->process_next_job() );

		$stored = $this->queue->find_job( $job->get( JobDTO::KEY_ID ) );
		$this->assertSame( JobDTO::STATUS_COMPLETED, $stored->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( 'done', $stored->get( JobDTO::KEY_RESULT ) );
	}

	public function test_an_empty_queue_has_nothing_to_process() : void {
		$this->assertFalse( ( new QueueWorker( $this->queue ) )->process_next_job() );
	}

	public function test_a_container_builds_the_handler() : void {
		$container = new class() implements ContainerInterface {
			public function get( string $id ) : mixed {
				return new InjectedJob( 'Hello' );
			}

			public function has( string $id ) : bool {
				return true;
			}
		};
		$job = $this->queue->push( InjectedJob::class, [ 'name' => 'Ada' ] );

		( new QueueWorker( $this->queue, $container ) )->process_next_job();

		$this->assertSame( 'Hello Ada', $this->queue->find_job( $job->get( JobDTO::KEY_ID ) )->get( JobDTO::KEY_RESULT ) );
	}

	public function test_a_callback_builds_the_handler() : void {
		$job = $this->queue->push( InjectedJob::class );

		( new QueueWorker( $this->queue, static fn( string $class ) => new $class( 'Hi' ) ) )->process_next_job();

		$this->assertSame( 'Hi world', $this->queue->find_job( $job->get( JobDTO::KEY_ID ) )->get( JobDTO::KEY_RESULT ) );
	}

	public function test_a_throwing_job_fails_with_the_formatted_error() : void {
		$job = $this->queue->push( RecordingJob::class, [ 'fail' => 'broken' ], max_attempts: 2 );

		( new QueueWorker( $this->queue ) )->process_next_job();

		$stored = $this->queue->find_job( $job->get( JobDTO::KEY_ID ) );
		$this->assertSame( JobDTO::STATUS_RETRYING, $stored->get( JobDTO::KEY_STATUS ) );
		$this->assertStringStartsWith( 'RuntimeException: broken in ', $stored->get( JobDTO::KEY_ERROR_MESSAGE ) );
	}

	public function test_the_error_format_is_translated() : void {
		Translation::set_translator( static fn( string $text ) : string => str_replace( 'on line', 'à la ligne', $text ) );
		$this->queue->push( RecordingJob::class, [ 'fail' => 'x' ], max_attempts: 1 );

		( new QueueWorker( $this->queue ) )->process_next_job();

		$this->assertStringContainsString( 'à la ligne', $this->queue->get_failed_jobs()[0]->get( JobDTO::KEY_ERROR_MESSAGE ) );
	}

	public function test_a_missing_class_fails_the_job_not_the_worker() : void {
		$this->store( 'Removed\\Job' );
		$this->queue->push( RecordingJob::class );

		$this->assertSame( 2, ( new QueueWorker( $this->queue ) )->process_within_time_budget( 10 ) );

		$this->assertCount( 1, RecordingJob::$runs );
		$this->assertStringContainsString( 'does not exist', $this->queue->get_failed_jobs()[0]->get( JobDTO::KEY_ERROR_MESSAGE ) );
	}

	public function test_a_class_that_is_not_a_handler_fails() : void {
		$this->store( stdClass::class );

		( new QueueWorker( $this->queue ) )->process_next_job();

		$this->assertStringContainsString( 'does not implement', $this->queue->get_failed_jobs()[0]->get( JobDTO::KEY_ERROR_MESSAGE ) );
	}

	public function test_a_resolver_returning_something_else_fails() : void {
		$this->queue->push( RecordingJob::class, max_attempts: 1 );

		( new QueueWorker( $this->queue, static fn() => new stdClass() ) )->process_next_job();

		$this->assertSame( 1, $this->queue->count_failed_jobs() );
		$this->assertSame( [], RecordingJob::$runs );
	}

	public function test_max_jobs_stops_the_loop() : void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->queue->push( RecordingJob::class, [ 'i' => $i ] );
		}

		$this->assertSame( 3, ( new QueueWorker( $this->queue, null, 3 ) )->start_processing() );
		$this->assertCount( 3, RecordingJob::$runs );
	}

	public function test_with_max_jobs_an_empty_queue_ends_the_loop() : void {
		$this->queue->push( RecordingJob::class );

		$this->assertSame( 1, ( new QueueWorker( $this->queue, null, 10 ) )->start_processing() );
	}

	public function test_a_stop_checker_stops_between_jobs() : void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->queue->push( RecordingJob::class );
		}

		$worker = new QueueWorker( $this->queue );
		$worker->set_stop_checker( static fn() : bool => count( RecordingJob::$runs ) >= 2 );

		$this->assertSame( 2, $worker->process_within_time_budget( 30 ) );
	}

	public function test_request_stop_does_not_carry_over_to_the_next_run() : void {
		$this->queue->push( RecordingJob::class );

		$worker = new QueueWorker( $this->queue );
		$worker->request_stop();

		$this->assertTrue( $worker->should_stop() );
		$this->assertSame( 1, $worker->process_within_time_budget( 10 ) );
	}

	public function test_a_memory_ceiling_stops_the_worker() : void {
		$this->queue->push( RecordingJob::class );

		$this->assertSame( 0, ( new QueueWorker( $this->queue, null, 0, 1 ) )->process_within_time_budget( 10 ) );
	}

	public function test_the_logger_gets_progress_lines() : void {
		$lines  = [];
		$worker = new QueueWorker( $this->queue );
		$worker->set_logger( static function ( string $line ) use ( &$lines ) : void {
			$lines[] = $line;
		} );
		$this->queue->push( RecordingJob::class );

		$worker->process_next_job();

		$this->assertStringContainsString( 'Processing job', $lines[0] );
		$this->assertStringContainsString( 'PROCESSED', $lines[1] );
	}

	public function test_handle_signals() : void {
		$worker = new QueueWorker( $this->queue );

		if ( ! function_exists( 'pcntl_signal' ) ) {
			$this->assertFalse( $worker->handle_signals() );
			return;
		}

		$this->assertTrue( $worker->handle_signals() );
		posix_kill( getmypid(), SIGTERM );
		$this->assertTrue( $worker->should_stop() );

		pcntl_signal( SIGTERM, SIG_DFL );
		pcntl_signal( SIGINT, SIG_DFL );
		pcntl_signal( SIGQUIT, SIG_DFL );
	}
}
