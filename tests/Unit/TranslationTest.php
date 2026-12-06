<?php
/**
 * The translation hook.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Unit;

use Callismart\Background\Schedule\DayMatchers\Weekdays;
use Callismart\Background\Translation;
use PHPUnit\Framework\TestCase;

final class TranslationTest extends TestCase {

	protected function tearDown() : void {
		Translation::set_translator( null );
	}

	public function test_strings_are_english_without_a_translator() : void {
		$this->assertSame( 'Every minute', Translation::__( 'Every minute' ) );
	}

	public function test_the_translator_receives_the_english_text() : void {
		Translation::set_translator( static fn( string $text ) : string => 'T:' . $text );

		$this->assertSame( 'T:Every minute', Translation::__( 'Every minute' ) );
		$this->assertSame( 'T:Weekly on %s', Translation::__( 'Weekly on %s' ) );
		$this->assertStringStartsWith( 'T:', Weekdays::day_name( 1 ) );
	}
}
