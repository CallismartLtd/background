<?php
/**
 * The schedule state stores.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\Exceptions\BackgroundException;
use Callismart\Background\Schedule\State\FileScheduleStateStore;
use Callismart\Background\Schedule\State\InMemoryScheduleStateStore;
use Callismart\Background\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class ScheduleStateStoreTest extends TestCase {
	use TempDirectory;

	protected function tearDown() : void {
		$this->remove_temp_dir();
	}

	public function test_in_memory() : void {
		$store = new InMemoryScheduleStateStore( [ 'a' => [ 'x' => 1 ] ] );
		$this->assertSame( [ 'a' => [ 'x' => 1 ] ], $store->load() );

		$store->save( [] );
		$this->assertSame( [], $store->load() );
	}

	public function test_file_round_trip_creates_the_directory() : void {
		$file  = $this->temp_dir() . '/nested/dir/schedule.json';
		$store = new FileScheduleStateStore( $file );

		$this->assertSame( [], $store->load() );

		$store->save( [ 'task' => [ 'last_ran_at' => '2026-01-01 00:00:00' ] ] );

		$this->assertSame( [ 'task' => [ 'last_ran_at' => '2026-01-01 00:00:00' ] ], ( new FileScheduleStateStore( $file ) )->load() );
		$this->assertSame( [ 'schedule.json' ], array_values( array_diff( scandir( dirname( $file ) ), [ '.', '..' ] ) ) );
	}

	public function test_a_damaged_file_reads_as_empty() : void {
		$file = $this->temp_dir() . '/schedule.json';
		file_put_contents( $file, 'garbage' );

		$this->assertSame( [], ( new FileScheduleStateStore( $file ) )->load() );
	}

	public function test_an_unwritable_place_throws() : void {
		$blocker = $this->temp_dir() . '/file';
		file_put_contents( $blocker, '' );

		$this->expectException( BackgroundException::class );

		( new FileScheduleStateStore( $blocker . '/schedule.json' ) )->save( [] );
	}
}
