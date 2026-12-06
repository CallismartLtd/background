<?php
/**
 * ScheduledTask: patterns, next runs, time zones and descriptions.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\Schedule\ScheduledTask;
use Callismart\Background\Translation;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduledTaskTest extends TestCase {

	protected function tearDown() : void {
		Translation::set_translator( null );
	}

	private static function utc( string $time ) : DateTimeImmutable {
		return new DateTimeImmutable( $time, new DateTimeZone( 'UTC' ) );
	}

	private static function task() : ScheduledTask {
		return new ScheduledTask( 'test', static function () : void {} );
	}

	public function test_an_interval_task_runs_on_its_first_check_then_every_interval() : void {
		$task = self::task()->every_minutes( 15 );

		$this->assertSame( '2026-01-01 10:00:00', $task->compute_next_run( self::utc( '2026-01-01 10:00:00' ), true )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2026-01-01 10:15:00', $task->compute_next_run( self::utc( '2026-01-01 10:00:00' ) )->format( 'Y-m-d H:i:s' ) );
		$this->assertTrue( $task->is_due( null ) );
		$this->assertFalse( $task->is_due( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ) );
		$this->assertTrue( $task->is_due( new DateTimeImmutable( '-16 minutes', new DateTimeZone( 'UTC' ) ) ) );
	}

	public function test_a_task_without_a_schedule_never_runs() : void {
		$task = self::task();

		$this->assertFalse( $task->has_schedule() );
		$this->assertFalse( $task->is_due( null ) );
	}

	public function test_daily_at_picks_the_next_slot() : void {
		$task = self::task()->daily_at( '08:00', '20:00' );

		$this->assertSame( '2026-01-01 20:00:00', $task->compute_next_run( self::utc( '2026-01-01 08:00:00' ) )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2026-01-01 08:00:00', $task->compute_next_run( self::utc( '2026-01-01 08:00:00' ), true )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2026-01-02 08:00:00', $task->compute_next_run( self::utc( '2026-01-01 21:00:00' ) )->format( 'Y-m-d H:i:s' ) );
	}

	public function test_a_late_run_does_not_drift_the_schedule() : void {
		$task = self::task()->daily_at( '03:00' );

		$this->assertSame( '2026-01-02 03:00:00', $task->compute_next_run( self::utc( '2026-01-01 03:47:12' ) )->format( 'Y-m-d H:i:s' ) );
	}

	public function test_weekly_on() : void {
		// 2026-01-01 is a Thursday.
		$task = self::task()->weekly_on( [ 1, 5 ], '09:30' );

		$this->assertSame( '2026-01-02 09:30:00', $task->compute_next_run( self::utc( '2026-01-01 12:00:00' ) )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2026-01-05 09:30:00', $task->compute_next_run( self::utc( '2026-01-02 09:30:00' ) )->format( 'Y-m-d H:i:s' ) );
	}

	public function test_monthly_on() : void {
		$task = self::task()->monthly_on( [ 1, 15 ], '00:00' );

		$this->assertSame( '2026-02-01 00:00:00', $task->compute_next_run( self::utc( '2026-01-15 00:00:00' ) )->format( 'Y-m-d H:i:s' ) );
	}

	public function test_monthly_on_refuses_days_some_months_lack() : void {
		$this->expectException( InvalidArgumentException::class );

		self::task()->monthly_on( 31 );
	}

	public function test_every_n_days_and_months() : void {
		$days   = self::task()->every_days( 3, '06:00' );
		$first  = $days->compute_next_run( self::utc( '2026-01-01 07:00:00' ) );
		$second = $days->compute_next_run( $first );

		$this->assertSame( 3, (int) $first->diff( $second )->days );

		$months = self::task()->every_months( 2, 15, '06:00' );
		$a      = $months->compute_next_run( self::utc( '2026-01-01 00:00:00' ) );
		$b      = $months->compute_next_run( $a );

		$this->assertSame( '15', $a->format( 'd' ) );
		$this->assertSame( 2, ( (int) $b->format( 'n' ) - (int) $a->format( 'n' ) + 12 ) % 12 );
	}

	public function test_a_time_zone_moves_the_slot() : void {
		$task = self::task()->daily_at( '09:00' )->timezone( 'Africa/Lagos' );

		$this->assertTrue( $task->has_timezone() );
		$this->assertSame( '2026-01-01 08:00:00', $task->compute_next_run( self::utc( '2026-01-01 00:00:00' ) )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( 0, $task->compute_next_run( self::utc( '2026-01-01 00:00:00' ) )->getOffset() );
	}

	public function test_a_time_zone_follows_daylight_saving() : void {
		$task = self::task()->daily_at( '09:00' )->timezone( 'Europe/London' );

		$this->assertSame( '09:00', $task->compute_next_run( self::utc( '2026-01-10 00:00:00' ) )->format( 'H:i' ) );
		$this->assertSame( '08:00', $task->compute_next_run( self::utc( '2026-07-10 00:00:00' ) )->format( 'H:i' ) );
	}

	public function test_an_unknown_time_zone_is_refused() : void {
		$this->expectException( InvalidArgumentException::class );

		self::task()->timezone( 'Mars/Olympus' );
	}

	public static function descriptions() : array {
		return [
			'minute'    => [ static fn( ScheduledTask $t ) => $t->minutely(), 'Every minute' ],
			'15 min'    => [ static fn( ScheduledTask $t ) => $t->every_minutes( 15 ), 'Every 15 minutes' ],
			'hour'      => [ static fn( ScheduledTask $t ) => $t->hourly(), 'Every hour' ],
			'6 hours'   => [ static fn( ScheduledTask $t ) => $t->every_hours( 6 ), 'Every 6 hours' ],
			'daily'     => [ static fn( ScheduledTask $t ) => $t->daily_at( '20:00', '08:00' ), 'Daily at 08:00, 20:00' ],
			'zone'      => [ static fn( ScheduledTask $t ) => $t->daily_at( '08:00' )->timezone( 'Africa/Lagos' ), 'Daily at 08:00 (Africa/Lagos)' ],
			'none'      => [ static fn( ScheduledTask $t ) => $t, 'No schedule defined.' ],
		];
	}

	#[DataProvider( 'descriptions' )]
	public function test_descriptions( callable $configure, string $expected ) : void {
		$this->assertSame( $expected, $configure( self::task() )->get_schedule_description() );
	}

	public function test_descriptions_go_through_the_translator() : void {
		Translation::set_translator( static fn( string $text ) : string => 'Every %d minutes' === $text ? 'Toutes les %d minutes' : $text );

		$this->assertSame( 'Toutes les 5 minutes', self::task()->every_minutes( 5 )->get_schedule_description() );
	}

	public function test_execute_runs_the_callable() : void {
		$ran  = false;
		$task = new ScheduledTask( 'x', function () use ( &$ran ) : void {
			$ran = true;
		} );

		$task->execute();

		$this->assertTrue( $ran );
		$this->assertSame( 'x', $task->get_id() );
	}
}
