<?php
/**
 * Scheduler state in a JSON file.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Schedule\State;

use Callismart\Background\Exceptions\BackgroundException;

/**
 * Keeps the scheduler's state in a JSON file. Writes go to a temporary
 * file that then replaces the old one, so the file is never half written.
 * A file that cannot be decoded reads as empty: the scheduler then treats
 * every task as new (interval tasks run at once, calendar tasks wait for
 * their next slot).
 */
final class FileScheduleStateStore implements ScheduleStateStoreInterface {

	/**
	 * Constructor.
	 *
	 * @param string $file     Absolute path of the state file. Its directory is created when missing.
	 * @param int    $dir_perm Permissions for a directory this store creates.
	 */
	public function __construct(
		private string $file,
		private int $dir_perm = 0775
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function load() : array {
		clearstatcache( true, $this->file );

		if ( ! is_file( $this->file ) ) {
			return [];
		}

		$state = json_decode( (string) @file_get_contents( $this->file ), true );

		return is_array( $state ) ? $state : [];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @throws BackgroundException When the file cannot be written.
	 */
	public function save( array $state ) : void {
		$dir = dirname( $this->file );

		if ( ! is_dir( $dir ) && ! @mkdir( $dir, $this->dir_perm, true ) && ! is_dir( $dir ) ) {
			throw new BackgroundException( sprintf( 'FileScheduleStateStore: cannot create the directory %s.', $dir ) );
		}

		$temp = $this->file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		if ( false === @file_put_contents( $temp, json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" ) || ! @rename( $temp, $this->file ) ) {
			@unlink( $temp );
			throw new BackgroundException( sprintf( 'FileScheduleStateStore: cannot write %s.', $this->file ) );
		}
	}
}
