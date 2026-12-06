<?php
/**
 * The in-memory adapter passes the storage contract.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\Storage\InMemoryJobStorageAdapter;
use Callismart\Background\Queue\Storage\JobStorageAdapterInterface;
use Callismart\Background\Tests\Support\StorageAdapterContractTestCase;

final class InMemoryJobStorageAdapterTest extends StorageAdapterContractTestCase {

	protected function create_adapter() : JobStorageAdapterInterface {
		return new InMemoryJobStorageAdapter();
	}

	public function test_clear_forgets_everything() : void {
		$this->adapter->archive_failed_job( $this->adapter->enqueue( $this->job() ) );
		$this->adapter->enqueue( $this->job() );

		$this->adapter->clear();

		$this->assertSame( 0, $this->adapter->count_jobs() );
		$this->assertSame( 0, $this->adapter->count_failed_jobs() );
	}

	public function test_a_returned_job_does_not_change_the_stored_one() : void {
		$job = $this->adapter->enqueue( $this->job() );
		$job->set( JobDTO::KEY_STATUS, JobDTO::STATUS_COMPLETED );

		$this->assertSame( JobDTO::STATUS_PENDING, $this->adapter->get_job_by_id( $job->get( JobDTO::KEY_ID ) )->get( JobDTO::KEY_STATUS ) );
	}
}
