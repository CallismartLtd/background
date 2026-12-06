<?php
/**
 * Test job with a constructor dependency.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Fixtures;

use Callismart\Background\Jobs\JobHandlerInterface;

final class InjectedJob implements JobHandlerInterface {

	public function __construct( private string $greeting ) {}

	public function handle( array $payload = [] ) : mixed {
		return $this->greeting . ' ' . ( $payload['name'] ?? 'world' );
	}

	public static function get_job_name() : string {
		return 'Injected job';
	}

	public static function get_job_description() : string {
		return 'Needs a constructor argument.';
	}
}
