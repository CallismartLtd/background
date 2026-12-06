<?php
/**
 * Base of the database adapter tests: the storage contract on one database.
 *
 * SQLite always runs. MySQL and PostgreSQL run when a server is
 * reachable: set BACKGROUND_MYSQL_HOST or BACKGROUND_PGSQL_HOST (with
 * _PORT, _DB, _USER and _PASSWORD) to point the tests at one.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Support;

use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\Storage\DatabaseJobStorageAdapter;
use Callismart\Background\Queue\Storage\JobStorageAdapterInterface;
use Callismart\DBPrism\Database;

abstract class DatabaseAdapterTestCase extends StorageAdapterContractTestCase {

	protected Database $db;

	protected string $suffix;

	/**
	 * Settings of the database, for DatabaseFactory::make().
	 *
	 * @return array<string, mixed>
	 */
	abstract protected function config() : array;

	protected function create_adapter() : JobStorageAdapterInterface {
		$this->db     = DatabaseFactory::make( $this->config() );
		$this->suffix = bin2hex( random_bytes( 3 ) );

		$adapter = new DatabaseJobStorageAdapter( $this->db, 'bg_jobs_' . $this->suffix, 'bg_failed_' . $this->suffix );

		$this->assertTrue( $adapter->create_tables( 'bgj' . $this->suffix . '_', 'bgf' . $this->suffix . '_' ) );

		return $adapter;
	}

	protected function child_adapter_code() : ?string {
		return 'return new \Callismart\Background\Queue\Storage\DatabaseJobStorageAdapter( '
			. '\Callismart\Background\Tests\Support\DatabaseFactory::make( ' . var_export( $this->config(), true ) . ' ), '
			. var_export( 'bg_jobs_' . $this->suffix, true ) . ', ' . var_export( 'bg_failed_' . $this->suffix, true ) . ' );';
	}

	protected function tearDown() : void {
		if ( isset( $this->db ) ) {
			$this->db->exec( 'DROP TABLE IF EXISTS bg_jobs_' . $this->suffix );
			$this->db->exec( 'DROP TABLE IF EXISTS bg_failed_' . $this->suffix );
		}
	}

	public function test_create_tables_is_safe_to_repeat() : void {
		$adapter = new DatabaseJobStorageAdapter( $this->db, 'bg_jobs_' . $this->suffix, 'bg_failed_' . $this->suffix );

		$this->assertTrue( $adapter->create_tables( 'bgj' . $this->suffix . '_', 'bgf' . $this->suffix . '_' ) );
		$this->assertSame( 1, $adapter->enqueue( $this->job() )->get( JobDTO::KEY_ID ) );
	}
}
