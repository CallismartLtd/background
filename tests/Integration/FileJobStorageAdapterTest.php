<?php
/**
 * The file adapter passes the storage contract, across processes too.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Integration;

use Callismart\Background\Exceptions\StorageException;
use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\Storage\FileJobStorageAdapter;
use Callismart\Background\Queue\Storage\JobStorageAdapterInterface;
use Callismart\Background\Tests\Support\StorageAdapterContractTestCase;

final class FileJobStorageAdapterTest extends StorageAdapterContractTestCase {

	private string $dir;

	protected function create_adapter() : JobStorageAdapterInterface {
		$this->dir = sys_get_temp_dir() . '/bg-file-' . bin2hex( random_bytes( 4 ) );

		return new FileJobStorageAdapter( $this->dir . '/queue/jobs.json' );
	}

	protected function child_adapter_code() : ?string {
		return 'return new \Callismart\Background\Queue\Storage\FileJobStorageAdapter( ' . var_export( $this->dir . '/queue/jobs.json', true ) . ' );';
	}

	protected function tearDown() : void {
		foreach ( glob( $this->dir . '/queue/{,.}*', GLOB_BRACE ) ?: [] as $file ) {
			is_file( $file ) && unlink( $file );
		}

		@rmdir( $this->dir . '/queue' );
		@rmdir( $this->dir );
	}

	public function test_the_directory_is_created_and_jobs_survive_a_new_adapter() : void {
		$job = $this->adapter->enqueue( $this->job( [ JobDTO::KEY_PAYLOAD => [ 'kept' => true ] ] ) );

		$this->assertFileExists( $this->dir . '/queue/jobs.json' );

		$again = new FileJobStorageAdapter( $this->dir . '/queue/jobs.json' );

		$this->assertSame( [ 'kept' => true ], $again->get_job_by_id( $job->get( JobDTO::KEY_ID ) )?->get( JobDTO::KEY_PAYLOAD ) );
		$this->assertGreaterThan( $job->get( JobDTO::KEY_ID ), $again->enqueue( $this->job() )->get( JobDTO::KEY_ID ) );
	}

	public function test_a_damaged_file_is_never_overwritten() : void {
		$this->adapter->enqueue( $this->job() );
		file_put_contents( $this->dir . '/queue/jobs.json', '{"jobs": {"1": ' );

		try {
			$this->adapter->enqueue( $this->job() );
			$this->fail( 'A damaged file must stop writes.' );
		} catch ( StorageException $e ) {
			$this->assertStringContainsString( 'damaged', $e->getMessage() );
		}

		$this->assertSame( '{"jobs": {"1": ', file_get_contents( $this->dir . '/queue/jobs.json' ) );
	}

	public function test_no_temporary_files_are_left_behind() : void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->adapter->enqueue( $this->job() );
		}

		$this->assertSame( [], glob( $this->dir . '/queue/*.tmp' ) );
	}

	public function test_a_payload_that_json_cannot_hold_fails_cleanly() : void {
		$this->expectException( StorageException::class );

		$this->adapter->enqueue( $this->job( [ JobDTO::KEY_PAYLOAD => [ 'bad' => "\xB1\x31" ] ] ) );
	}
}
