<?php
/**
 * Test job: records its runs, returns or throws what its payload asks.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Fixtures;

use Callismart\Background\Jobs\JobHandlerInterface;
use RuntimeException;

final class RecordingJob implements JobHandlerInterface {

	/**
	 * Payloads of every run, in order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public static array $runs = [];

	public function handle( array $payload = [] ) : mixed {
		self::$runs[] = $payload;

		if ( isset( $payload['fail'] ) ) {
			throw new RuntimeException( (string) $payload['fail'] );
		}

		return $payload['return'] ?? null;
	}

	public static function get_job_name() : string {
		return 'Recording job';
	}

	public static function get_job_description() : string {
		return 'Records its runs for the tests.';
	}
}
