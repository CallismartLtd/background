<?php
/**
 * JobDTO casting, validation and copies.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Tests\Fixtures\RecordingJob;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class JobDTOTest extends TestCase {

	public function test_make_fills_the_defaults() : void {
		$job = JobDTO::make( RecordingJob::class, [ 'a' => 1 ] );

		$this->assertSame( RecordingJob::class, $job->get_job_class() );
		$this->assertSame( [ 'a' => 1 ], $job->get( JobDTO::KEY_PAYLOAD ) );
		$this->assertSame( JobDTO::QUEUE_DEFAULT, $job->get( JobDTO::KEY_QUEUE ) );
		$this->assertSame( 5, $job->get( JobDTO::KEY_PRIORITY ) );
		$this->assertSame( 3, $job->get( JobDTO::KEY_MAX_ATTEMPTS ) );
		$this->assertSame( JobDTO::STATUS_PENDING, $job->get( JobDTO::KEY_STATUS ) );
		$this->assertTrue( $job->is_dispatchable() );
		$this->assertTrue( $job->is_available() );
	}

	public function test_make_delays_the_job() : void {
		$job = JobDTO::make( RecordingJob::class, delay: 120 );

		$this->assertFalse( $job->is_available() );
		$this->assertEqualsWithDelta( time() + 120, $job->get( JobDTO::KEY_AVAILABLE_AT )->getTimestamp(), 2 );
	}

	public function test_make_refuses_a_class_that_is_not_a_handler() : void {
		$this->expectException( InvalidArgumentException::class );

		JobDTO::make( stdClass::class );
	}

	public function test_make_refuses_a_missing_class() : void {
		$this->expectException( InvalidArgumentException::class );

		JobDTO::make( 'No\\Such\\Job' );
	}

	public function test_a_stored_job_whose_class_was_removed_still_loads() : void {
		$job = new JobDTO( [ JobDTO::KEY_JOB_CLASS => '\\Removed\\Job', JobDTO::KEY_PAYLOAD => [] ] );

		$this->assertSame( 'Removed\\Job', $job->get_job_class() );
	}

	public function test_it_refuses_an_unknown_queue_or_priority() : void {
		$this->expectException( InvalidArgumentException::class );

		JobDTO::make( RecordingJob::class, queue: 'urgent' );
	}

	public function test_dates_are_utc_to_the_second() : void {
		$lagos = new DateTimeImmutable( '2026-01-02 10:30:15.750', new DateTimeZone( 'Africa/Lagos' ) );
		$job   = new JobDTO( [ JobDTO::KEY_JOB_CLASS => RecordingJob::class, JobDTO::KEY_CREATED_AT => $lagos ] );

		$created = $job->get( JobDTO::KEY_CREATED_AT );

		$this->assertSame( 0, $created->getOffset() );
		$this->assertSame( '2026-01-02 09:30:15.000000', $created->format( 'Y-m-d H:i:s.u' ) );
	}

	public function test_dates_load_from_strings_and_timestamps() : void {
		$job = new JobDTO( [
			JobDTO::KEY_JOB_CLASS    => RecordingJob::class,
			JobDTO::KEY_CREATED_AT   => '2026-03-04 05:06:07',
			JobDTO::KEY_AVAILABLE_AT => 1_700_000_000,
		] );

		$this->assertSame( '2026-03-04 05:06:07', $job->get( JobDTO::KEY_CREATED_AT )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( 1_700_000_000, $job->get( JobDTO::KEY_AVAILABLE_AT )->getTimestamp() );
	}

	public function test_with_returns_a_changed_copy() : void {
		$job  = JobDTO::make( RecordingJob::class );
		$copy = $job->with( JobDTO::KEY_STATUS, JobDTO::STATUS_RUNNING );

		$this->assertSame( JobDTO::STATUS_PENDING, $job->get( JobDTO::KEY_STATUS ) );
		$this->assertSame( JobDTO::STATUS_RUNNING, $copy->get( JobDTO::KEY_STATUS ) );
	}

	public function test_max_attempts() : void {
		$job = JobDTO::make( RecordingJob::class, max_attempts: 2 );

		$this->assertFalse( $job->with( JobDTO::KEY_ATTEMPTS, 1 )->has_exceeded_max_attempts() );
		$this->assertTrue( $job->with( JobDTO::KEY_ATTEMPTS, 2 )->has_exceeded_max_attempts() );
	}

	public function test_to_array_round_trips() : void {
		$job  = JobDTO::make( RecordingJob::class, [ 'x' => [ 1, 2 ] ], JobDTO::QUEUE_LOW, 2 );
		$copy = new JobDTO( $job->to_array() );

		$this->assertEquals( $job->to_array(), $copy->to_array() );
	}
}
