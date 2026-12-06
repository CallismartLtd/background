<?php
/**
 * A temporary directory per test.
 *
 * @package Callismart\Background\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Background\Tests\Support;

trait TempDirectory {

	private ?string $temp_dir = null;

	private function temp_dir() : string {
		if ( null === $this->temp_dir ) {
			$this->temp_dir = sys_get_temp_dir() . '/background-test-' . bin2hex( random_bytes( 6 ) );
			mkdir( $this->temp_dir, 0777, true );
		}

		return $this->temp_dir;
	}

	private function remove_temp_dir() : void {
		if ( null === $this->temp_dir || ! is_dir( $this->temp_dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->temp_dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		rmdir( $this->temp_dir );
		$this->temp_dir = null;
	}
}
