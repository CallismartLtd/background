<?php
/**
 * Builds DBPrism databases for the tests.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Support;

use Callismart\DBPrism\Adapters\MysqliAdapter;
use Callismart\DBPrism\Adapters\PostgresAdapter;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;

final class DatabaseFactory {

	/**
	 * A connected database.
	 *
	 * @param array<string, mixed> $config DBConfigDTO settings.
	 */
	public static function make( array $config ) : Database {
		$dto     = new DBConfigDTO( $config );
		$adapter = match ( $config['driver'] ) {
			'sqlite' => new SqliteAdapter( $dto ),
			'mysql'  => new MysqliAdapter( $dto ),
			'pgsql'  => new PostgresAdapter( $dto ),
		};

		$adapter->connect();

		return new Database( $adapter );
	}

	/**
	 * Settings of a network database from the environment, or null when
	 * none is configured or it cannot be reached.
	 *
	 * @param string $driver mysql or pgsql.
	 * @return array<string, mixed>|null
	 */
	public static function network_config( string $driver ) : ?array {
		$env  = 'BACKGROUND_' . strtoupper( $driver ) . '_';
		$host = getenv( $env . 'HOST' );

		if ( false === $host || '' === $host ) {
			return null;
		}

		$config = [
			'driver'   => $driver,
			'host'     => $host,
			'port'     => (int) ( getenv( $env . 'PORT' ) ?: ( 'mysql' === $driver ? 3306 : 5432 ) ),
			'dbname'   => getenv( $env . 'DB' ) ?: 'background_test',
			'username' => getenv( $env . 'USER' ) ?: ( 'mysql' === $driver ? 'root' : 'postgres' ),
			'password' => getenv( $env . 'PASSWORD' ) ?: '',
		];

		try {
			$db = self::make( $config );

			return $db->get_adapter()->is_connected() ? $config : null;
		} catch ( \Throwable ) {
			return null;
		}
	}
}
