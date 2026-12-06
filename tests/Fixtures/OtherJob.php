<?php
/**
 * A second test job class, for filters.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Fixtures;

use Callismart\Background\Jobs\JobHandlerInterface;

final class OtherJob implements JobHandlerInterface {

	public function handle( array $payload = [] ) : mixed {
		return 'other';
	}

	public static function get_job_name() : string {
		return 'Other job';
	}

	public static function get_job_description() : string {
		return 'A second job class.';
	}
}
