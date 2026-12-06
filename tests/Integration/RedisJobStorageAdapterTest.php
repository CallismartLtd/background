<?php
/**
 * The Redis adapter passes the storage contract, across processes too.
 *
 * Runs when a Redis server is reachable: BACKGROUND_REDIS_HOST and
 * BACKGROUND_REDIS_PORT, default 127.0.0.1:6379.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Integration;

use Callismart\Background\Exceptions\StorageException;
use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\Storage\JobStorageAdapterInterface;
use Callismart\Background\Queue\Storage\RedisJobStorageAdapter;
use Callismart\Background\Tests\Support\StorageAdapterContractTestCase;
use Redis;

final class RedisJobStorageAdapterTest extends StorageAdapterContractTestCase {

	private Redis $redis;

	private string $prefix;

	private static function host() : string {
		return getenv( 'BACKGROUND_REDIS_HOST' ) ?: '127.0.0.1';
	}

	private static function port() : int {
		return (int) ( getenv( 'BACKGROUND_REDIS_PORT' ) ?: 6379 );
	}

	protected function setUp() : void {
		if ( ! extension_loaded( 'redis' ) ) {
			$this->markTestSkipped( 'The redis extension is not loaded.' );
		}

		$this->redis = new Redis();

		try {
			$this->redis->connect( self::host(), self::port(), 1.0 );
		} catch ( \RedisException ) {
			$this->markTestSkipped( 'No Redis server at ' . self::host() . ':' . self::port() . '.' );
		}

		$this->prefix = 'bgtest:' . bin2hex( random_bytes( 4 ) ) . ':';

		parent::setUp();
	}

	protected function create_adapter() : JobStorageAdapterInterface {
		return new RedisJobStorageAdapter( $this->redis, $this->prefix );
	}

	protected function child_adapter_code() : ?string {
		return '$r = new \Redis(); $r->connect( ' . var_export( self::host(), true ) . ', ' . self::port() . ' ); '
			. 'return new \Callismart\Background\Queue\Storage\RedisJobStorageAdapter( $r, ' . var_export( $this->prefix, true ) . ' );';
	}

	protected function tearDown() : void {
		if ( isset( $this->redis, $this->prefix ) && $this->redis->isConnected() ) {
			$this->redis->setOption( Redis::OPT_PREFIX, '' );
			$keys = $this->redis->keys( $this->prefix . '*' );

			if ( [] !== $keys ) {
				$this->redis->del( $keys );
			}
		}
	}

	public function test_a_serializer_is_refused() : void {
		$this->redis->setOption( Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP );

		try {
			$this->expectException( StorageException::class );
			new RedisJobStorageAdapter( $this->redis, $this->prefix );
		} finally {
			$this->redis->setOption( Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE );
		}
	}

	public function test_the_connection_prefix_is_honoured() : void {
		$this->redis->setOption( Redis::OPT_PREFIX, 'app:' );

		$adapter = new RedisJobStorageAdapter( $this->redis, $this->prefix );
		$job     = $adapter->enqueue( $this->job() );

		$this->assertSame( $job->get( JobDTO::KEY_ID ), $adapter->get_job_by_id( $job->get( JobDTO::KEY_ID ) )?->get( JobDTO::KEY_ID ) );
		$this->assertSame( $job->get( JobDTO::KEY_ID ), $adapter->dequeue()?->get( JobDTO::KEY_ID ) );
		$this->assertSame( 1, $adapter->count_jobs_by_status( JobDTO::STATUS_RUNNING ) );

		$this->redis->setOption( Redis::OPT_PREFIX, '' );
		$this->assertSame( 1, $this->redis->exists( 'app:' . $this->prefix . 'job:' . $job->get( JobDTO::KEY_ID ) ) );
		$this->redis->del( $this->redis->keys( 'app:' . $this->prefix . '*' ) );
	}

	public function test_a_large_backlog_is_claimed_in_priority_order() : void {
		for ( $i = 0; $i < 1500; $i++ ) {
			$this->adapter->enqueue( $this->job( [ JobDTO::KEY_PRIORITY => 5, JobDTO::KEY_AVAILABLE_AT => $this->ago( 100 ) ] ) );
		}

		$urgent = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_PRIORITY => 1, JobDTO::KEY_AVAILABLE_AT => $this->ago( 1 ) ] ) );

		$this->assertSame( $urgent->get( JobDTO::KEY_ID ), $this->adapter->dequeue()?->get( JobDTO::KEY_ID ) );
	}

	public function test_scripts_are_reloaded_after_a_script_flush() : void {
		$this->adapter->enqueue( $this->job() );
		$this->redis->script( 'flush' );

		$this->assertNotNull( $this->adapter->dequeue() );
	}

	public function test_indexes_hold_no_stale_entries() : void {
		$job = $this->adapter->enqueue( $this->job() );
		$this->adapter->dequeue();
		$this->adapter->update_job( $this->adapter->get_job_by_id( $job->get( JobDTO::KEY_ID ) )->with( JobDTO::KEY_STATUS, JobDTO::STATUS_COMPLETED )->set( JobDTO::KEY_COMPLETED_AT, JobDTO::now() ) );
		$this->adapter->purge_completed_jobs( 0 );

		$this->assertSame( [ $this->prefix . 'seq' ], $this->redis->keys( $this->prefix . '*' ), 'only the ID counter is left' );
	}
}
