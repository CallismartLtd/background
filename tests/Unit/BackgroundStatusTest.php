<?php
/**
 * BackgroundStatus heartbeats.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\BackgroundStatus;
use Callismart\Background\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class BackgroundStatusTest extends TestCase {
	use TempDirectory;

	protected function tearDown() : void {
		$this->remove_temp_dir();
	}

	private function make_status() : BackgroundStatus {
		return new BackgroundStatus( $this->temp_dir() . '/var/background.json' );
	}

	public function test_nothing_recorded() : void {
		$status = $this->make_status();

		$this->assertSame( [], $status->read() );
		$this->assertNull( $status->last( 'cron' ) );
		$this->assertNull( $status->age( 'cron' ) );
		$this->assertNull( $status->latest() );
	}

	public function test_record_creates_the_directory_and_keeps_other_sources() : void {
		$status = $this->make_status();

		$this->assertTrue( $status->record( BackgroundStatus::SOURCE_CRON, [ 'jobs' => 2 ] ) );
		$this->assertTrue( $status->record( BackgroundStatus::SOURCE_WORKER, [ 'pid' => 7 ] ) );

		$cron = $status->last( BackgroundStatus::SOURCE_CRON );
		$this->assertSame( 2, $cron['jobs'] );
		$this->assertSame( PHP_VERSION, $cron['php'] );
		$this->assertSame( PHP_SAPI, $cron['sapi'] );
		$this->assertSame( 7, $status->last( BackgroundStatus::SOURCE_WORKER )['pid'] );
		$this->assertLessThanOrEqual( 1, $status->age( BackgroundStatus::SOURCE_CRON ) );
	}

	public function test_the_lock_file_stays() : void {
		$status = $this->make_status();
		$status->record( 'cron' );

		$this->assertFileExists( $status->get_file() . '.lock' );
		$this->assertSame( [ 'background.json', 'background.json.lock' ], array_values( array_diff( scandir( dirname( $status->get_file() ) ), [ '.', '..' ] ) ) );
	}

	public function test_latest_picks_the_youngest_and_filters() : void {
		$status = $this->make_status();
		mkdir( dirname( $status->get_file() ) );
		file_put_contents(
			$status->get_file(),
			json_encode( [
				'url'    => [ 'at' => gmdate( DATE_ATOM, time() - 100 ), 'schedules' => true ],
				'cron'   => [ 'at' => gmdate( DATE_ATOM, time() - 30 ), 'schedules' => true ],
				'worker' => [ 'at' => gmdate( DATE_ATOM, time() - 5 ) ],
				'broken' => 'nope',
				'no_at'  => [ 'jobs' => 1 ],
			] )
		);

		$this->assertSame( 'worker', $status->latest()['source'] );
		$this->assertSame( 'cron', $status->latest( null, true )['source'] );
		$this->assertSame( 'url', $status->latest( [ 'url' ] )['source'] );
		$this->assertEqualsWithDelta( 100, $status->latest( [ 'url' ] )['age'], 2 );
		$this->assertArrayNotHasKey( 'broken', $status->read() );
	}

	public function test_a_damaged_file_reads_as_empty_and_is_replaced() : void {
		$status = $this->make_status();
		mkdir( dirname( $status->get_file() ) );
		file_put_contents( $status->get_file(), '{not json' );

		$this->assertSame( [], $status->read() );
		$this->assertTrue( $status->record( 'cron' ) );
		$this->assertNotNull( $status->last( 'cron' ) );
	}
}
