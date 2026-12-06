<?php
/**
 * Background status class file.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background;

/**
 * Heartbeats of whatever runs background work, in one JSON file.
 *
 * Every runner records when it last ran and how, so an application can say
 * "the scheduler last ran 40 seconds ago from cron (PHP 8.4 CLI)" instead
 * of guessing from overdue tasks:
 *
 *   {
 *     "url":    { "at": "...", "php": "8.4.21", "sapi": "fpm-fcgi", "schedules": true, "tasks": 2, "jobs": 5, "seconds": 1.4 },
 *     "cron":   { ... },
 *     "worker": { "at": "...", "php": "8.4.21", "sapi": "cli", "pid": 1234 }
 *   }
 *
 * Sources are free-form names; the SOURCE_* constants are suggestions.
 * A file, not a database: a cron URL and a worker write it often and must
 * not need the database to do so. Writes are locked and atomic.
 */
final class BackgroundStatus {

	/**
	 * Suggested runner sources.
	 */
	public const SOURCE_URL    = 'url';     // A public cron URL, called by an external service.
	public const SOURCE_CRON   = 'cron';    // A console command run from crontab.
	public const SOURCE_WORKER = 'worker';  // A long-running queue worker.
	public const SOURCE_MANUAL = 'manual';  // Someone ran it by hand (an admin button, a command).

	/**
	 * Heartbeat key marking a run of the scheduled tasks.
	 *
	 * BackgroundRunner sets it; set it yourself when you run the scheduler
	 * some other way, so BackgroundRunner's throttle counts that run.
	 */
	public const KEY_SCHEDULES = 'schedules';

	/**
	 * Constructor.
	 *
	 * @param string $file     Absolute path of the status file.
	 * @param int    $dir_perm Permissions of a directory created for it.
	 */
	public function __construct(
		private string $file,
		private int $dir_perm = 0775
	) {}

	/**
	 * The status file.
	 *
	 * @return string
	 */
	public function get_file() : string {
		return $this->file;
	}

	/**
	 * Record that a runner ran now.
	 *
	 * @param string               $source A runner name, such as one of the SOURCE_* constants.
	 * @param array<string, mixed> $data   What it did (tasks, jobs, seconds...).
	 * @return bool Whether the heartbeat was saved.
	 */
	public function record( string $source, array $data = [] ) : bool {
		$entry = [
			'at'   => gmdate( DATE_ATOM ),
			'php'  => PHP_VERSION,
			'sapi' => PHP_SAPI,
		] + $data;

		$dir = dirname( $this->file );

		if ( ! is_dir( $dir ) && ! @mkdir( $dir, $this->dir_perm, true ) && ! is_dir( $dir ) ) {
			return false;
		}

		// The lock file is never deleted: deleting it would let a second
		// writer lock a new file while the first still holds the old one.
		$lock = @fopen( $this->file . '.lock', 'c' );

		if ( false === $lock ) {
			return false;
		}

		try {
			if ( ! flock( $lock, LOCK_EX ) ) {
				return false;
			}

			$all            = $this->read();
			$all[ $source ] = $entry;

			$json = json_encode( $all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
			$tmp  = $this->file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';

			if ( false === $json || false === @file_put_contents( $tmp, $json . "\n" ) ) {
				@unlink( $tmp );
				return false;
			}

			if ( ! @rename( $tmp, $this->file ) ) {
				@unlink( $tmp );
				return false;
			}

			return true;
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/**
	 * Every recorded heartbeat.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function read() : array {
		if ( ! is_file( $this->file ) ) {
			return [];
		}

		$data = json_decode( (string) @file_get_contents( $this->file ), true );

		return is_array( $data ) ? array_filter( $data, 'is_array' ) : [];
	}

	/**
	 * One runner's last heartbeat.
	 *
	 * @param string $source
	 * @return array<string, mixed>|null
	 */
	public function last( string $source ) : ?array {
		return $this->read()[ $source ] ?? null;
	}

	/**
	 * Seconds since a runner's last heartbeat.
	 *
	 * @param string $source
	 * @return int|null Null when it never ran.
	 */
	public function age( string $source ) : ?int {
		$entry = $this->last( $source );

		return null === $entry ? null : self::entry_age( $entry );
	}

	/**
	 * The most recent heartbeat, with its source.
	 *
	 * @param string[]|null $sources Only these sources; null for all.
	 * @param bool          $schedules_only Only heartbeats of runs of the scheduled tasks (KEY_SCHEDULES).
	 * @return array{source: string, at: string, age: int}|null Null when none ran.
	 */
	public function latest( ?array $sources = null, bool $schedules_only = false ) : ?array {
		$latest = null;

		foreach ( $this->read() as $source => $entry ) {
			if ( null !== $sources && ! in_array( (string) $source, $sources, true ) ) {
				continue;
			}

			if ( $schedules_only && true !== ( $entry[ self::KEY_SCHEDULES ] ?? null ) ) {
				continue;
			}

			$age = self::entry_age( $entry );

			if ( null !== $age && ( null === $latest || $age < $latest['age'] ) ) {
				$latest = [ 'source' => (string) $source, 'at' => (string) $entry['at'], 'age' => $age ];
			}
		}

		return $latest;
	}

	/**
	 * Seconds since a heartbeat.
	 *
	 * @param array<string, mixed> $entry
	 * @return int|null Null when its time is missing or unreadable.
	 */
	private static function entry_age( array $entry ) : ?int {
		$at = is_string( $entry['at'] ?? null ) ? strtotime( $entry['at'] ) : false;

		return false === $at ? null : max( 0, time() - $at );
	}
}
