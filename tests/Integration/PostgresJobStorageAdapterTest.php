<?php
/**
 * The database adapter on Postgres, when a server is configured.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Integration;

use Callismart\Background\Tests\Support\DatabaseAdapterTestCase;
use Callismart\Background\Tests\Support\DatabaseFactory;

final class PostgresJobStorageAdapterTest extends DatabaseAdapterTestCase {

	protected function setUp() : void {
		if ( null === DatabaseFactory::network_config( 'pgsql' ) ) {
			$this->markTestSkipped( 'Set BACKGROUND_PGSQL_HOST to run against a server.' );
		}

		parent::setUp();
	}

	protected function config() : array {
		return (array) DatabaseFactory::network_config( 'pgsql' );
	}
}
