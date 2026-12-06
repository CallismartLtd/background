<?php
/**
 * BackgroundRunner: lock, throttle, pause and the run itself.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\BackgroundRunner;
use Callismart\Background\BackgroundStatus;
use Callismart\Background\PauseSignalInterface;
use Callismart\Background\Queue\JobQueue;
use Callismart\Background\Queue\Storage\InMemoryJobStorageAdapter;
use Callismart\Background\Schedule\Scheduler;
use Callismart\Background\Schedule\State\InMemoryScheduleStateStore;
use Callismart\Background\Tests\Fixtures\RecordingJob;
use Callismart\Background\Tests\Support\TempDirectory;
use Callismart\Background\Workers\QueueWorker;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BackgroundRunnerTest extends TestCase {
	use TempDirectory;

	private Scheduler $scheduler;
	private JobQueue $queue;
	private BackgroundStatus $status;
	private string $lock;

	/**
	 * Reasons the pause signal gives, one per call; the last repeats.
	 *
	 * @var array<int, string|null>
	 */
	private array $reasons = [ null ];

	protected function setUp() : void {
		RecordingJob::$runs = [];
		$this->queue        = new JobQueue( new InMemoryJobStorageAdapter() );
		$this->scheduler    = new Scheduler( new InMemoryScheduleStateStore(), $this->queue );
		$this->status       = new BackgroundStatus( $this->temp_dir() . '/background.json' );
		$this->lock         = $this->temp_dir() . '/background.lock';
	}

	protected function tearDown() : void {
		$this->remove_temp_dir();
	}

	private function runner( bool $with_worker = true ) : BackgroundRunner {
		$pause = new class( $this->reasons ) implements PauseSignalInterface {
			public function __construct( private array &$reasons ) {}

			public function reason() : ?string {
				return count( $this->reasons ) > 1 ? array_shift( $this->reasons ) : $this->reasons[0];
			}
		};

		return new BackgroundRunner(
			$this->scheduler,
			$with_worker ? new QueueWorker( $this->queue ) : null,
			$this->status,
			$this->lock,
			$pause
		);
	}

	public function test_it_runs_due_tasks_then_the_queue() : void {
		$this->scheduler->call( 'ok', static function () : void {} )->hourly();
		$this->scheduler->call( 'bad', static function () : void {
			throw new RuntimeException( 'nope' );
		} )->hourly();
		$this->queue->push( RecordingJob::class );
		$this->queue->push( RecordingJob::class );

		$lines  = [];
		$result = $this->runner()->run(
			BackgroundStatus::SOURCE_CRON,
			[ 'via' => 'test' ],
			10,
			static function ( string $line ) use ( &$lines ) : void {
				$lines[] = $line;
			}
		);

		$this->assertSame( BackgroundRunner::RAN, $result['result'] );
		$this->assertSame( 2, $result['tasks'] );
		$this->assertSame( 1, $result['failed'] );
		$this->assertSame( 2, $result['jobs'] );
		$this->assertContains( 'Task ok ran', $lines );
		$this->assertContains( 'Task bad failed: nope', $lines );

		$heartbeat = $this->status->last( BackgroundStatus::SOURCE_CRON );
		$this->assertSame( 'test', $heartbeat['via'] );
		$this->assertTrue( $heartbeat[ BackgroundStatus::KEY_SCHEDULES ] );
		$this->assertSame( 2, $heartbeat['jobs'] );
	}

	public function test_without_a_worker_only_the_schedules_run() : void {
		$this->queue->push( RecordingJob::class );

		$result = $this->runner( false )->run( 'cron' );

		$this->assertSame( 0, $result['jobs'] );
		$this->assertSame( [], RecordingJob::$runs );
	}

	public function test_a_held_lock_means_busy() : void {
		$handle = fopen( $this->lock, 'c' );
		flock( $handle, LOCK_EX );

		try {
			$this->assertSame( [ 'result' => BackgroundRunner::BUSY ], $this->runner()->run( 'cron' ) );
		} finally {
			flock( $handle, LOCK_UN );
			fclose( $handle );
		}

		$this->assertSame( BackgroundRunner::RAN, $this->runner()->run( 'cron' )['result'] );
		$this->assertFileExists( $this->lock );
	}

	public function test_a_lock_held_by_another_process_means_busy() : void {
		$code = sprintf(
			'$h = fopen( %s, "c" ); flock( $h, LOCK_EX ); echo "locked\n"; fflush( STDOUT ); sleep( 3 );',
			var_export( $this->lock, true )
		);
		$process = proc_open( [ PHP_BINARY, '-r', $code ], [ 1 => [ 'pipe', 'w' ] ], $pipes );

		try {
			$this->assertSame( "locked\n", fgets( $pipes[1] ) );
			$this->assertSame( BackgroundRunner::BUSY, $this->runner()->run( 'cron' )['result'] );
		} finally {
			proc_terminate( $process );
			fclose( $pipes[1] );
			proc_close( $process );
		}
	}

	public function test_min_interval_throttles_after_a_recent_schedules_run() : void {
		$this->runner()->run( 'cron' );

		$this->assertSame( [ 'result' => BackgroundRunner::THROTTLED ], $this->runner()->run( 'url', min_interval: 55 ) );
		$this->assertSame( BackgroundRunner::RAN, $this->runner()->run( 'url' )['result'] );
	}

	public function test_a_worker_heartbeat_does_not_throttle() : void {
		$this->status->record( BackgroundStatus::SOURCE_WORKER, [ 'pid' => 1 ] );

		$this->assertSame( BackgroundRunner::RAN, $this->runner()->run( 'url', min_interval: 55 )['result'] );
	}

	public function test_a_pause_skips_the_run_and_records_why() : void {
		$this->reasons = [ PauseSignalInterface::REASON_PAUSED ];
		$this->scheduler->call( 'ok', static function () : void {
			throw new RuntimeException( 'must not run' );
		} )->hourly();

		$result = $this->runner()->run( 'cron' );

		$this->assertSame( BackgroundRunner::PAUSED, $result['result'] );
		$this->assertSame( 'paused', $this->status->last( 'cron' )['skipped'] );
	}

	public function test_other_reasons_report_updating() : void {
		$this->reasons = [ PauseSignalInterface::REASON_CHANGED ];

		$result = $this->runner()->run( 'cron' );

		$this->assertSame( BackgroundRunner::UPDATING, $result['result'] );
		$this->assertSame( 'changed', $result['reason'] );
	}

	public function test_a_pause_during_the_run_leaves_the_rest_due() : void {
		// Before the run: go. Before the first task: go. Then paused.
		$this->reasons = [ null, null, PauseSignalInterface::REASON_UPDATING ];
		$this->scheduler->call( 'a', static function () : void {} )->hourly();
		$this->scheduler->call( 'b', static function () : void {} )->hourly();
		$this->queue->push( RecordingJob::class );

		$result = $this->runner()->run( 'cron' );

		$this->assertSame( 1, $result['tasks'] );
		$this->assertSame( 0, $result['jobs'] );
		$this->assertArrayHasKey( 'b', $this->scheduler->get_due_tasks() );
	}
}
