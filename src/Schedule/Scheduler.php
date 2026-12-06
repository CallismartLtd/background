<?php
/**
 * Scheduler class file.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Schedule;

use Callismart\Background\Exceptions\BackgroundException;
use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\JobQueue;
use Callismart\Background\Schedule\State\ScheduleStateStoreInterface;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Manages and runs recurring scheduled tasks.
 *
 * Tasks live in memory: register them on every run, then let a trigger
 * (cron, the command line, a cron URL) call run_due_tasks(). Only their
 * run history is saved, in one entry of a state store, so nothing needs a
 * database table:
 *
 *   $scheduler = new Scheduler( new FileScheduleStateStore( $dir . '/schedule.json' ), $queue );
 *
 *   $scheduler->call( 'clean_tmp', fn () => clean_tmp() )->daily_at( '03:00' );
 *   $scheduler->dispatch( SendDigestJob::class )->weekly_on( 'monday', '08:00' );
 *   $scheduler->synchronize_state();
 *
 *   $scheduler->run_due_tasks();
 *
 * synchronize_state() drops the history of tasks that are no longer
 * registered, so call it once every task is registered, never before.
 */
class Scheduler {

	/**
	 * Registered tasks keyed by task ID.
	 *
	 * @var array<string, ScheduledTask>
	 */
	private array $tasks = [];

	/**
	 * Default time zone of the tasks' clock times.
	 *
	 * @var DateTimeZone|null
	 */
	private ?DateTimeZone $timezone = null;

	/*
	|----------------------
	| CONSTRUCTOR
	|----------------------
	*/

	/**
	 * Class constructor.
	 *
	 * @param ScheduleStateStoreInterface $state    Where the run history is kept.
	 * @param JobQueue|null               $queue    The job queue, for dispatch().
	 * @param DateTimeZone|string|null    $timezone Time zone of clock times for tasks without their own; UTC when null.
	 * @throws InvalidArgumentException On an unknown zone name.
	 */
	public function __construct(
		protected ScheduleStateStoreInterface $state,
		protected ?JobQueue $queue = null,
		DateTimeZone|string|null $timezone = null
	) {
		if ( is_string( $timezone ) ) {
			try {
				$timezone = new DateTimeZone( $timezone );
			} catch ( \Exception ) {
				throw new InvalidArgumentException( sprintf( 'Scheduler: "%s" is not a known time zone.', $timezone ) );
			}
		}

		$this->timezone = $timezone;
	}

	/*
	|---------------------
	| TASK REGISTRATION
	|---------------------
	*/

	/**
	 * Register a callable as a scheduled task.
	 *
	 * Returns the ScheduledTask so the fluent schedule methods
	 * can be chained immediately:
	 *
	 *   $this->call( 'schedule_id', $fn )->daily_at( '02:00' );
	 *
	 * @param string   $id       The Schedule ID.
	 * @param callable $callable Any PHP callable.
	 * @return ScheduledTask Fluent - chain schedule methods on the returned object.
	 */
	public function call( string $id, callable $callable ) : ScheduledTask {
		$task = new ScheduledTask( $id, $callable );
		$this->register( $task );

		return $task;
	}

	/**
	 * Register a queued job dispatch as a scheduled task.
	 *
	 * Shorthand for the common pattern of dispatching a JobDTO on a
	 * recurring schedule. The job is pushed onto the queue each time
	 * the task fires - the worker processes it asynchronously.
	 *
	 *   $this
	 *       ->dispatch( PruneAnalyticsLogsJob::class, ['retention_days' => 90] )
	 *       ->weekly_on( 'sunday', '03:00' );
	 *
	 * @param string               $job_class Fully-qualified job handler class name.
	 * @param array<string, mixed> $payload   Payload passed to the job handler.
	 * @param string               $queue     Queue to dispatch onto. Default: 'low'.
	 * @param string|null          $id        Task ID; defaults to the job class. Give one to schedule a class twice.
	 * @return ScheduledTask Fluent - chain schedule methods on the returned object.
	 * @throws BackgroundException When the scheduler has no job queue.
	 * @throws InvalidArgumentException When the class is not a job handler.
	 */
	public function dispatch(
		string $job_class,
		array $payload = [],
		string $queue = JobDTO::QUEUE_LOW,
		?string $id = null
	) : ScheduledTask {
		if ( null === $this->queue ) {
			throw new BackgroundException( 'Scheduler: pass a JobQueue to the constructor to dispatch jobs.' );
		}

		JobDTO::assert_handler_class( $job_class );

		$task = new ScheduledTask(
			$id ?? $job_class,
			function () use ( $job_class, $payload, $queue ) : void {
				$this->queue->dispatch(
					JobDTO::make(
						job_class: $job_class,
						payload: $payload,
						queue: $queue,
					)
				);
			}
		);

		$this->register( $task );

		return $task;
	}

	/**
	 * Register a ScheduledTask instance directly.
	 *
	 * Replaces any previously registered task with the same ID.
	 *
	 * @param ScheduledTask $task
	 * @return void
	 */
	public function register( ScheduledTask $task ) : void {
		if ( null !== $this->timezone && ! $task->has_timezone() ) {
			$task->timezone( $this->timezone );
		}

		$this->tasks[ $task->get_id() ] = $task;
	}

	/**
	 * Unregister a task by its ID.
	 *
	 * The task's persisted execution state is removed as well.
	 *
	 * @param string $task_id
	 * @return bool True if found and removed, false otherwise.
	 */
	public function unregister( string $task_id ) : bool {
		if ( ! isset( $this->tasks[ $task_id ] ) ) {
			return false;
		}

		unset( $this->tasks[ $task_id ] );

		$this->remove_task_state( $task_id );

		return true;
	}

	/*
	|----------
	| RUNNER
	|----------
	*/

	/**
	 * Evaluate all registered tasks and run any that are due.
	 *
	 * This is the single entry point called by any runner -
	 * system crontab, CLI script, or web hook. The runner provides
	 * the tick; the scheduler decides what fires.
	 *
	 * Each due task is executed, its last_ran_at is updated, and any
	 * exception is caught and recorded so one failing task never
	 * prevents the others from running.
	 *
	 * @return array<string, bool> Map of task_id => success for tasks that ran.
	 */
	public function run_due_tasks() : array {
		$results = [];

		foreach ( $this->get_due_tasks() as $id => $task ) {
			$results[ $id ] = null === $this->run_task( $id );
		}

		return $results;
	}

	/**
	 * Run one registered task now, whether or not it is due, and record the outcome.
	 *
	 * Use it for a "run now" button or command too, so a task runs and is
	 * recorded the same way everywhere.
	 *
	 * @param string $task_id
	 * @return string|null Null on success; the error message on failure.
	 * @throws \InvalidArgumentException When no task has this ID.
	 */
	public function run_task( string $task_id ) : ?string {
		$task = $this->get_task( $task_id );

		if ( null === $task ) {
			throw new InvalidArgumentException( sprintf( 'No scheduled task "%s" is registered.', $task_id ) );
		}

		try {
			$task->execute();
		} catch ( \Throwable $e ) {
			$this->record_task_failed( $task_id, $e->getMessage() );

			return $e->getMessage();
		}

		$this->record_task_ran( $task_id, $task );

		return null;
	}

	/*
	|--------------------
	| INSPECTION API
	|--------------------
	*/

	/**
	 * Return all registered tasks.
	 *
	 * @return array<string, ScheduledTask>
	 */
	public function get_tasks() : array {
		return $this->tasks;
	}

	/**
	 * Return a registered task by ID.
	 *
	 * @param string $task_id
	 * @return ScheduledTask|null
	 */
	public function get_task( string $task_id ) : ?ScheduledTask {
		return $this->tasks[ $task_id ] ?? null;
	}

	/**
	 * Whether a task is registered.
	 *
	 * @param string $task_id
	 * @return bool
	 */
	public function has_task( string $task_id ) : bool {
		return isset( $this->tasks[ $task_id ] );
	}

	/**
	 * Return all tasks that are currently due.
	 *
	 * @return array<string, ScheduledTask>
	 */
	public function get_due_tasks() : array {
		$due = [];

		foreach ( $this->tasks as $id => $task ) {
			$state = $this->get_task_state( $id );

			if ( $task->is_due( $state['last_ran_at'], $state['first_scheduled_at'] ) ) {
				$due[ $id ] = $task;
			}
		}

		return $due;
	}

	/**
	 * Return the persisted execution state for a task.
	 *
	 * @param string $task_id
	 * @return array{
	 *     last_ran_at: DateTimeImmutable|null,
	 *     next_run_at: DateTimeImmutable|null,
	 *     first_scheduled_at: DateTimeImmutable|null,
	 *     last_error:  string|null,
	 * }
	 */
	public function get_task_state( string $task_id ) : array {
		$state = $this->get_persisted_state();

		$raw = $state[ $task_id ] ?? null;

		if ( empty( $raw ) || ! is_array( $raw ) ) {
			$task = $this->tasks[ $task_id ] ?? null;
			if ( null === $task ) {
				return [ 'last_ran_at' => null, 'next_run_at' => null, 'first_scheduled_at' => null, 'last_error' => null ];
			}

			$raw = [];
		}

		if ( isset( $this->tasks[ $task_id ] ) && $this->initialize_first_run_state( $task_id, $this->tasks[ $task_id ], $raw ) ) {
			$state = $this->get_persisted_state();
			$raw = $state[ $task_id ] ?? $raw;
		}

		return [
			'last_ran_at' => ! empty( $raw['last_ran_at'] )
				? new DateTimeImmutable( $raw['last_ran_at'], new DateTimeZone( 'UTC' ) )
				: null,

			'next_run_at' => ! empty( $raw['next_run_at'] )
				? new DateTimeImmutable( $raw['next_run_at'], new DateTimeZone( 'UTC' ) )
				: null,

			'first_scheduled_at' => ! empty( $raw['first_scheduled_at'] )
				? new DateTimeImmutable( $raw['first_scheduled_at'], new DateTimeZone( 'UTC' ) )
				: null,

			'last_error' => $raw['last_error'] ?? null,
		];
	}

	/**
	 * Return all registered tasks with their current execution state.
	 *
	 * Useful for building an admin dashboard showing task health.
	 *
	 * @return array<string, array{
	 *     task: ScheduledTask,
	 *     state: array{
	 *         last_ran_at: DateTimeImmutable|null,
	 *         next_run_at: DateTimeImmutable|null,
	 *         first_scheduled_at: DateTimeImmutable|null,
	 *         last_error: string|null
	 *     }
	 * }>
	 */
	public function get_tasks_with_state() : array {
		$result = [];

		foreach ( $this->tasks as $id => $task ) {
			$result[ $id ] = [
				'task'  => $task,
				'state' => $this->get_task_state( $id ),
			];
		}

		return $result;
	}

	/*
	|------------------------
	| STATE PERSISTENCE
	|------------------------
	*/

	/**
	 * Return all persisted scheduler execution state.
	 *
	 * @return array<string, array{
	 *     last_ran_at?: string|null,
	 *     next_run_at?: string|null,
	 *     first_scheduled_at?: string|null,
	 *     last_error?: string|null
	 * }>
	 */
	protected function get_persisted_state() : array {
		return $this->state->load();
	}

	/**
	 * Persist all scheduler execution state.
	 *
	 * @param array<string, array<string, mixed>> $state
	 * @return void
	 */
	protected function set_persisted_state( array $state ) : void {
		$this->state->save( $state );
	}

	/**
	 * Synchronize persisted execution state with registered tasks.
	 *
	 * State belonging to tasks that are no longer registered is removed.
	 * Registered tasks without run history receive a first-scheduled baseline
	 * and their initial next-run time, so the scheduler and health checks can
	 * reason about their first occurrence.
	 *
	 * Call it once every task is registered: the history of any task
	 * missing at that moment is deleted.
	 *
	 * @return void
	 */
	public function synchronize_state() : void {
		$state = $this->get_persisted_state();

		foreach ( array_keys( $state ) as $task_id ) {
			if ( ! isset( $this->tasks[ $task_id ] ) ) {
				unset( $state[ $task_id ] );
			}
		}

		foreach ( $this->tasks as $task_id => $task ) {
			$raw = $state[ $task_id ] ?? [];
			$raw = is_array( $raw ) ? $raw : [];
			$this->initialize_first_run_state( $task_id, $task, $raw, $state );
		}

		$this->set_persisted_state( $state );
	}

	/**
	 * Give a task without a successful run a stable first-schedule baseline.
	 *
	 * @param array<string, mixed> $raw   Task state, updated in place.
	 * @param array<string, array<string, mixed>>|null $all Persisted state to update in place.
	 * @return bool Whether state changed.
	 */
	private function initialize_first_run_state( string $task_id, ScheduledTask $task, array &$raw, ?array &$all = null ) : bool {
		$changed = false;
		$utc = new DateTimeZone( 'UTC' );

		if ( empty( $raw['first_scheduled_at'] ) ) {
			$raw['first_scheduled_at'] = ( new DateTimeImmutable( 'now', $utc ) )->format( 'Y-m-d H:i:s' );
			$changed = true;
		}

		if ( empty( $raw['next_run_at'] ) && $task->has_schedule() ) {
			$first = new DateTimeImmutable( $raw['first_scheduled_at'], $utc );
			$last  = ! empty( $raw['last_ran_at'] ) ? new DateTimeImmutable( $raw['last_ran_at'], $utc ) : null;
			$next  = null === $last ? $task->compute_next_run( $first, true ) : $task->compute_next_run( $last );
			$raw['next_run_at'] = $next->format( 'Y-m-d H:i:s' );
			$changed = true;
		}

		if ( $changed ) {
			if ( null === $all ) {
				$all = $this->get_persisted_state();
				$all[ $task_id ] = $raw;
				$this->set_persisted_state( $all );
			} else {
				$all[ $task_id ] = $raw;
			}
		}

		return $changed;
	}

	/**
	 * Remove the persisted execution state for a task.
	 *
	 * @param string $task_id
	 * @return void
	 */
	protected function remove_task_state( string $task_id ) : void {
		$state = $this->get_persisted_state();

		if ( ! array_key_exists( $task_id, $state ) ) {
			return;
		}

		unset( $state[ $task_id ] );

		$this->set_persisted_state( $state );
	}

	/**
	 * Record a successful task execution and compute the next run time.
	 *
	 * @param string        $task_id
	 * @param ScheduledTask $task
	 * @return void
	 */
	public function record_task_ran( string $task_id, ScheduledTask $task ) : void {
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$next_run = $task->compute_next_run( $now );

		$state = $this->get_persisted_state();

		$previous = $state[ $task_id ] ?? [];
		$state[ $task_id ] = [
			'last_ran_at' => $now->format( 'Y-m-d H:i:s' ),
			'next_run_at' => $next_run->format( 'Y-m-d H:i:s' ),
			'first_scheduled_at' => is_array( $previous )
				? ( $previous['first_scheduled_at'] ?? $now->format( 'Y-m-d H:i:s' ) )
				: $now->format( 'Y-m-d H:i:s' ),
			'last_error'  => null,
		];

		$this->set_persisted_state( $state );
	}

	/**
	 * Record a failed task execution.
	 *
	 * Preserves the last_ran_at and next_run_at from the previous
	 * successful run so the task remains scheduled for retry.
	 *
	 * @param string $task_id
	 * @param string $error_message
	 * @return void
	 */
	public function record_task_failed( string $task_id, string $error_message ) : void {
		$state = $this->get_persisted_state();

		$existing = $state[ $task_id ] ?? [];

		$state[ $task_id ] = array_merge(
			is_array( $existing ) ? $existing : [],
			[
				'last_error' => $error_message,
			]
		);

		$this->set_persisted_state( $state );
	}
}
