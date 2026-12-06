<?php
/**
 * Job handler contract.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Jobs;

/**
 * A job handler is the code that runs a queued job.
 *
 * The job itself (JobDTO) only names the handler class and carries its
 * payload; the worker builds the handler (through a container or a
 * resolver callback, see QueueWorker) and calls handle() with the payload.
 *
 *   final class SendWelcomeEmailJob implements JobHandlerInterface {
 *       public function __construct( private Mailer $mailer ) {}
 *
 *       public function handle( array $payload = [] ) : mixed {
 *           return $this->mailer->send( $payload['email'], 'Welcome!' );
 *       }
 *
 *       public static function get_job_name() : string {
 *           return 'Send welcome email';
 *       }
 *
 *       public static function get_job_description() : string {
 *           return 'Emails a new user after they sign up.';
 *       }
 *   }
 *
 *   $queue->push( SendWelcomeEmailJob::class, [ 'email' => 'jane@example.com' ] );
 *
 * Throw to fail the job: the queue retries it until it runs out of
 * attempts, then moves it to the failed jobs archive. Whatever handle()
 * returns is stored as the job's result, so return something that
 * json_encode() can store (a scalar, an array or null).
 *
 * A job can run more than once (a retry, or a worker that died after the
 * work was done but before it was recorded), so make handlers idempotent.
 */
interface JobHandlerInterface {

	/**
	 * Run the job.
	 *
	 * @param array<string, mixed> $payload The payload the job was dispatched with.
	 * @return mixed The job's result, stored with the job. Must be JSON-encodable.
	 * @throws \Throwable To fail the job.
	 */
	public function handle( array $payload = [] ) : mixed;

	/**
	 * Short human-readable name, for admin screens and logs.
	 *
	 * @return string
	 */
	public static function get_job_name() : string;

	/**
	 * One-sentence description of what the job does.
	 *
	 * @return string
	 */
	public static function get_job_description() : string;
}
