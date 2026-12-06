<?php
/**
 * The database adapter on SQLite.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Integration;

use Callismart\Background\Tests\Support\DatabaseAdapterTestCase;

final class SqliteJobStorageAdapterTest extends DatabaseAdapterTestCase {

	private static ?string $file = null;

	protected function config() : array {
		self::$file ??= sys_get_temp_dir() . '/bg-sqlite-' . bin2hex( random_bytes( 4 ) ) . '.db';

		return [ 'driver' => 'sqlite', 'dbname' => self::$file ];
	}

	public static function tearDownAfterClass() : void {
		if ( null !== self::$file ) {
			foreach ( [ '', '-wal', '-shm', '-journal' ] as $suffix ) {
				@unlink( self::$file . $suffix );
			}
		}
	}
}
