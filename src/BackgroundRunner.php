<?php
/**
 * Background runner class file.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background;

use Callismart\Background\Schedule\Scheduler;
use Callismart\Background\Workers\QueueWorker;
use Throwable;

/**
 * Runs the background work that is due: scheduled tasks, then a slice of
 * the queue. Share one runner between every periodic trigger, so they all
 * behave alike:
 *
 *  - a console command, from crontab or a hosting panel's cron jobs;
 *  - a cron URL, called by an external service.
 *
 *   $result = $runner->run( BackgroundStatus::SOURCE_CRON );
 *   $result = $runner->run( BackgroundStatus::SOURCE_URL, min_interval: 55 );
 *
 * Only due work runs: a trigger can make it happen sooner, never more
 * often or differently. On top of that:
 *
 *  - one run at a time (a non-blocking lock; a second trigger returns BUSY);
 *  - with a min_interval, nothing if the schedules ran that recently (THROTTLED),
 *    for a public URL anyone can call;
 *  - nothing while the pause signal says so (PAUSED, UPDATING, or its own reason);
 *  - the queue stops within a time budget, never mid-job.
 *
 * Each run records a heartbeat in BackgroundStatus.
 */
final class BackgroundRunner {

	/**
	 * Results.
	 */
	public const RAN       = 'ran';
	public const BUSY      = 'busy';       // Another run holds the lock.
	public const THROTTLED = 'throttled';  // The schedules ran less than min_interval seconds ago.
	public const UPDATING  = 'updating';   // The pause signal reports an update.
	public const PAUSED    = 'paused';     // The pause signal holds background work for another reason.

	/**
	 * Default queue time budget for a console run, in seconds (cron starts one a minute).
	 */
	public const CLI_QUEUE_BUDGET = 45;

	/**
	 * Default queue time budget for a web run, in seconds.
	 */
	public const WEB_QUEUE_BUDGET = 25;

	/**
	 * Constructor.
	 *
	 * @param Scheduler            $scheduler Scheduled tasks.
	 * @param QueueWorker|null     $worker    Processes queued jobs; null to run only the schedules.
	 * @param BackgroundStatus     $status    Heartbeats.
	 * @param string               $lock_file Absolute path of the run lock. Never deleted.
	 * @param PauseSignalInterface $pause     Holds background work (updates, maintenance).
	 */
	public function __construct(
		private Scheduler $scheduler,
		private ?QueueWorker $worker,
		private BackgroundStatus $status,
		private string $lock_file,
		private PauseSignalInterface $pause = new NeverPause()
	) {}

	/**
	 * Run the due scheduled tasks, then queued jobs for the time budget.
	 *
	 * @param string               $source       Who triggered the run, such as one of BackgroundStatus::SOURCE_*.
	 * @param array<string, mixed> $meta         Extra heartbeat data.
	 * @param int|null             $budget       Queue seconds; defaults to CLI_QUEUE_BUDGET or WEB_QUEUE_BUDGET.
	 * @param callable|null        $log          fn( string $line ): void for progress lines.
	 * @param int                  $min_interval Return THROTTLED when the schedules ran less than this many seconds ago. 0 = no throttle.
	 * @return array{result: string, reason?: string, tasks?: int, failed?: int, jobs?: int, seconds?: float}
	 */
	public function run( string $source, array $meta = [], ?int $budget = null, ?callable $log = null, int $min_interval = 0 ) : array {
		$lock = @fopen( $this->lock_file, 'c' );

		if ( false === $lock ) {
			return [ 'result' => self::BUSY ];
		}

		// The lock file is never deleted: deleting it would let a second
		// run lock a new file while the first still holds the old one.
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock );

			return [ 'result' => self::BUSY ];
		}

		try {
			if ( $min_interval > 0 ) {
				$latest = $this->status->latest( null, true );

				if ( null !== $latest && $latest['age'] < $min_interval ) {
					return [ 'result' => self::THROTTLED ];
				}
			}

			$meta[ BackgroundStatus::KEY_SCHEDULES ] = true;

			if ( null !== ( $reason = $this->pause->reason() ) ) {
				$this->status->record( $source, $meta + [ 'skipped' => $reason ] );

				return [
					'result' => PauseSignalInterface::REASON_PAUSED === $reason ? self::PAUSED : self::UPDATING,
					'reason' => $reason,
				];
			}

			return $this->run_locked( $source, $meta, $budget ?? ( 'cli' === PHP_SAPI ? self::CLI_QUEUE_BUDGET : self::WEB_QUEUE_BUDGET ), $log );
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/**
	 * The run itself, under the lock.
	 *
	 * @param string               $source
	 * @param array<string, mixed> $meta
	 * @param int                  $budget
	 * @param callable|null        $log
	 * @return array{result: string, tasks: int, failed: int, jobs: int, seconds: float}
	 */
	private function run_locked( string $source, array $meta, int $budget, ?callable $log ) : array {
		$started = microtime( true );
		$tasks   = 0;
		$failed  = 0;

		foreach ( array_keys( $this->scheduler->get_due_tasks() ) as $id ) {
			// A pause may start while tasks run; leave the rest due.
			if ( null !== $this->pause->reason() ) {
				break;
			}

			try {
				$error = $this->scheduler->run_task( (string) $id );
			} catch ( Throwable $e ) {
				$error = $e->getMessage();
			}

			++$tasks;

			if ( null !== $error ) {
				++$failed;
			}

			$log && $log( null === $error ? sprintf( 'Task %s ran', $id ) : sprintf( 'Task %s failed: %s', $id, $error ) );
		}

		$jobs = 0;

		if ( null !== $this->worker && null === $this->pause->reason() ) {
			$this->worker->set_logger( $log );
			$this->worker->set_stop_checker( fn() : bool => null !== $this->pause->reason() );

			try {
				$jobs = $this->worker->process_within_time_budget( max( 1, $budget ) );
			} catch ( Throwable $e ) {
				$log && $log( 'The queue stopped: ' . $e->getMessage() );
			} finally {
				$this->worker->set_logger( null );
				$this->worker->set_stop_checker( null );
			}
		}

		$summary = [
			'tasks'   => $tasks,
			'failed'  => $failed,
			'jobs'    => $jobs,
			'seconds' => round( microtime( true ) - $started, 2 ),
		];

		$this->status->record( $source, $meta + $summary );

		return [ 'result' => self::RAN ] + $summary;
	}
}
