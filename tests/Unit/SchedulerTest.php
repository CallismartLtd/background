<?php
/**
 * Scheduler: registration, due tasks, state and dispatching jobs.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\Exceptions\BackgroundException;
use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\JobQueue;
use Callismart\Background\Queue\Storage\InMemoryJobStorageAdapter;
use Callismart\Background\Schedule\Scheduler;
use Callismart\Background\Schedule\State\CallbackScheduleStateStore;
use Callismart\Background\Schedule\State\InMemoryScheduleStateStore;
use Callismart\Background\Tests\Fixtures\RecordingJob;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SchedulerTest extends TestCase {

	private InMemoryScheduleStateStore $state;

	protected function setUp() : void {
		$this->state = new InMemoryScheduleStateStore();
	}

	private function past( int $seconds ) : string {
		return gmdate( 'Y-m-d H:i:s', time() - $seconds );
	}

	public function test_a_new_interval_task_is_due_and_runs_once() : void {
		$runs      = 0;
		$scheduler = new Scheduler( $this->state );
		$scheduler->call( 'count', function () use ( &$runs ) : void {
			++$runs;
		} )->every_minutes( 5 );

		$this->assertSame( [ 'count' => true ], $scheduler->run_due_tasks() );
		$this->assertSame( [], $scheduler->run_due_tasks() );
		$this->assertSame( 1, $runs );

		$state = $scheduler->get_task_state( 'count' );
		$this->assertNotNull( $state['last_ran_at'] );
		$this->assertSame( 300, $state['next_run_at']->getTimestamp() - $state['last_ran_at']->getTimestamp() );
	}

	public function test_a_task_is_due_again_after_its_interval() : void {
		$this->state->save( [ 'count' => [ 'last_ran_at' => $this->past( 301 ), 'first_scheduled_at' => $this->past( 3600 ) ] ] );

		$scheduler = new Scheduler( $this->state );
		$scheduler->call( 'count', static function () : void {} )->every_minutes( 5 );

		$this->assertArrayHasKey( 'count', $scheduler->get_due_tasks() );
	}

	public function test_a_failure_is_recorded_and_the_task_stays_due() : void {
		$scheduler = new Scheduler( $this->state );
		$scheduler->call( 'broken', static function () : void {
			throw new RuntimeException( 'nope' );
		} )->hourly();

		$this->assertSame( 'nope', $scheduler->run_task( 'broken' ) );
		$this->assertSame( 'nope', $scheduler->get_task_state( 'broken' )['last_error'] );
		$this->assertArrayHasKey( 'broken', $scheduler->get_due_tasks() );
	}

	public function test_a_success_clears_the_last_error() : void {
		$this->state->save( [ 'ok' => [ 'last_error' => 'old' ] ] );

		$scheduler = new Scheduler( $this->state );
		$scheduler->call( 'ok', static function () : void {} )->hourly();
		$scheduler->run_task( 'ok' );

		$this->assertNull( $scheduler->get_task_state( 'ok' )['last_error'] );
	}

	public function test_running_an_unknown_task_throws() : void {
		$this->expectException( InvalidArgumentException::class );

		( new Scheduler( $this->state ) )->run_task( 'missing' );
	}

	public function test_a_calendar_task_waits_for_its_slot() : void {
		$scheduler = new Scheduler( $this->state );
		$hour      = gmdate( 'H:i', time() + 7200 );
		$scheduler->call( 'later', static function () : void {} )->daily_at( $hour );

		$this->assertSame( [], $scheduler->get_due_tasks() );
		$this->assertNotNull( $scheduler->get_task_state( 'later' )['next_run_at'] );
	}

	public function test_synchronize_state_drops_unknown_tasks_and_seeds_new_ones() : void {
		$this->state->save( [ 'gone' => [ 'last_ran_at' => $this->past( 10 ) ] ] );

		$scheduler = new Scheduler( $this->state );
		$scheduler->call( 'new', static function () : void {} )->hourly();
		$scheduler->synchronize_state();

		$saved = $this->state->load();
		$this->assertArrayNotHasKey( 'gone', $saved );
		$this->assertArrayHasKey( 'first_scheduled_at', $saved['new'] );
		$this->assertArrayHasKey( 'next_run_at', $saved['new'] );
	}

	public function test_unregister_forgets_the_state() : void {
		$scheduler = new Scheduler( $this->state );
		$scheduler->call( 'temp', static function () : void {} )->hourly();
		$scheduler->run_task( 'temp' );

		$this->assertTrue( $scheduler->unregister( 'temp' ) );
		$this->assertFalse( $scheduler->unregister( 'temp' ) );
		$this->assertFalse( $scheduler->has_task( 'temp' ) );
		$this->assertArrayNotHasKey( 'temp', $this->state->load() );
	}

	public function test_dispatch_queues_the_job() : void {
		$queue     = new JobQueue( new InMemoryJobStorageAdapter() );
		$scheduler = new Scheduler( $this->state, $queue );
		$scheduler->dispatch( RecordingJob::class, [ 'n' => 1 ] )->hourly();

		$scheduler->run_due_tasks();

		$job = $queue->claim_next_job();
		$this->assertSame( RecordingJob::class, $job->get_job_class() );
		$this->assertSame( [ 'n' => 1 ], $job->get( JobDTO::KEY_PAYLOAD ) );
		$this->assertSame( JobDTO::QUEUE_LOW, $job->get( JobDTO::KEY_QUEUE ) );
		$this->assertTrue( $scheduler->has_task( RecordingJob::class ) );
	}

	public function test_dispatch_needs_a_queue() : void {
		$this->expectException( BackgroundException::class );

		( new Scheduler( $this->state ) )->dispatch( RecordingJob::class );
	}

	public function test_dispatch_refuses_a_class_that_is_not_a_handler() : void {
		$this->expectException( InvalidArgumentException::class );

		( new Scheduler( $this->state, new JobQueue( new InMemoryJobStorageAdapter() ) ) )->dispatch( \stdClass::class );
	}

	public function test_the_default_time_zone_applies_to_tasks_without_one() : void {
		$scheduler = new Scheduler( $this->state, null, 'Africa/Lagos' );
		$plain     = $scheduler->call( 'plain', static function () : void {} )->daily_at( '09:00' );
		$own       = $scheduler->call( 'own', static function () : void {} )->daily_at( '09:00' )->timezone( 'Asia/Tokyo' );

		$this->assertSame( 'Africa/Lagos', $plain->get_timezone()->getName() );
		$this->assertSame( 'Asia/Tokyo', $own->get_timezone()->getName() );
	}

	public function test_an_unknown_default_time_zone_is_refused() : void {
		$this->expectException( InvalidArgumentException::class );

		new Scheduler( $this->state, null, 'Nowhere/Land' );
	}

	public function test_a_callback_store_reads_and_writes_through_the_app() : void {
		$stored    = [];
		$scheduler = new Scheduler(
			new CallbackScheduleStateStore(
				static function () use ( &$stored ) : array {
					return $stored;
				},
				static function ( array $state ) use ( &$stored ) : void {
					$stored = $state;
				}
			)
		);
		$scheduler->call( 'cb', static function () : void {} )->hourly();
		$scheduler->run_due_tasks();

		$this->assertArrayHasKey( 'last_ran_at', $stored['cb'] );
	}

	public function test_tasks_with_state() : void {
		$scheduler = new Scheduler( $this->state );
		$scheduler->call( 'a', static function () : void {} )->hourly();

		$all = $scheduler->get_tasks_with_state();

		$this->assertSame( 'a', $all['a']['task']->get_id() );
		$this->assertArrayHasKey( 'next_run_at', $all['a']['state'] );
	}
}
