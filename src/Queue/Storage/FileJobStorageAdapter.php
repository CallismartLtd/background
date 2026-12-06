<?php
/**
 * File storage adapter.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Queue\Storage;

use Callismart\Background\Exceptions\StorageException;
use JsonException;

/**
 * Keeps jobs in one JSON file, for sites without a database or Redis.
 *
 * Every change locks the file (flock on "<file>.lock"), reads it, and
 * writes the new content to a temporary file that then replaces the old
 * one, so a crash mid-write never leaves a half-written queue and two
 * workers never claim the same job.
 *
 * The whole queue is read and written on every change, so keep it small:
 * a few thousand jobs at most. Purge completed jobs regularly
 * (JobQueue::purge_completed_jobs()). Keep the file on a local disk:
 * file locks are not reliable on network file systems.
 */
class FileJobStorageAdapter extends ArrayJobStorageAdapter {

	/**
	 * Constructor.
	 *
	 * @param string $file      Absolute path of the queue file. Its directory is created when missing.
	 * @param int    $dir_perm  Permissions for a directory this adapter creates.
	 * @param int    $file_perm Permissions for the queue file.
	 */
	public function __construct(
		private string $file,
		private int $dir_perm = 0775,
		private int $file_perm = 0664
	) {
		if ( '' === trim( $file ) ) {
			throw new StorageException( 'FileJobStorageAdapter: the queue file path is empty.' );
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_adapter_id() : string {
		return 'file';
	}

	/**
	 * The queue file.
	 *
	 * @return string
	 */
	public function get_file() : string {
		return $this->file;
	}

	/**
	 * {@inheritdoc}
	 */
	protected function read_state() : array {
		return $this->locked(
			LOCK_SH,
			fn () : array => $this->load()
		);
	}

	/**
	 * {@inheritdoc}
	 */
	protected function write_state( callable $change ) : mixed {
		return $this->locked(
			LOCK_EX,
			function () use ( $change ) : mixed {
				[ $state, $result ] = $change( $this->load() );

				$this->save( $state );

				return $result;
			}
		);
	}

	/**
	 * Run a callback while holding the lock.
	 *
	 * The lock file is never deleted: deleting it would let a process
	 * that opens the path afterwards lock a new file while another
	 * process still holds the old one.
	 *
	 * @template T
	 * @param int           $mode     LOCK_SH or LOCK_EX.
	 * @param callable(): T $callback
	 * @return T
	 * @throws StorageException When the lock cannot be taken.
	 */
	private function locked( int $mode, callable $callback ) : mixed {
		$this->ensure_directory();

		$lock = @fopen( $this->file . '.lock', 'c' );

		if ( false === $lock ) {
			throw new StorageException( sprintf( 'FileJobStorageAdapter: cannot open the lock file %s.lock.', $this->file ) );
		}

		try {
			if ( ! flock( $lock, $mode ) ) {
				throw new StorageException( sprintf( 'FileJobStorageAdapter: cannot lock %s.', $this->file ) );
			}

			try {
				return $callback();
			} finally {
				flock( $lock, LOCK_UN );
			}
		} finally {
			fclose( $lock );
		}
	}

	/**
	 * Read the queue file.
	 *
	 * @return array<string, mixed>
	 * @throws StorageException When the file exists but cannot be read or decoded.
	 */
	private function load() : array {
		clearstatcache( true, $this->file );

		if ( ! is_file( $this->file ) ) {
			return static::empty_state();
		}

		$json = @file_get_contents( $this->file );

		if ( false === $json ) {
			throw new StorageException( sprintf( 'FileJobStorageAdapter: cannot read %s.', $this->file ) );
		}

		if ( '' === $json ) {
			return static::empty_state();
		}

		try {
			$state = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			// Refuse to overwrite a queue that cannot be read: its jobs would be lost.
			throw new StorageException( sprintf( 'FileJobStorageAdapter: %s is damaged (%s). Fix or remove it.', $this->file, $e->getMessage() ), 0, $e );
		}

		return static::normalize_state( $state );
	}

	/**
	 * Write the queue file atomically: a temporary file, then a rename.
	 *
	 * @param array<string, mixed> $state
	 * @return void
	 * @throws StorageException When it cannot be written.
	 */
	private function save( array $state ) : void {
		try {
			$json = json_encode( $state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		} catch ( JsonException $e ) {
			throw new StorageException( 'FileJobStorageAdapter: a job payload or result cannot be stored as JSON: ' . $e->getMessage(), 0, $e );
		}

		$temp = $this->file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		if ( false === @file_put_contents( $temp, $json ) ) {
			@unlink( $temp );
			throw new StorageException( sprintf( 'FileJobStorageAdapter: cannot write %s.', $temp ) );
		}

		@chmod( $temp, $this->file_perm );

		if ( ! @rename( $temp, $this->file ) ) {
			@unlink( $temp );
			throw new StorageException( sprintf( 'FileJobStorageAdapter: cannot replace %s.', $this->file ) );
		}
	}

	/**
	 * Create the queue file's directory when missing.
	 *
	 * @return void
	 * @throws StorageException When it cannot be created.
	 */
	private function ensure_directory() : void {
		$dir = dirname( $this->file );

		if ( is_dir( $dir ) ) {
			return;
		}

		if ( ! @mkdir( $dir, $this->dir_perm, true ) && ! is_dir( $dir ) ) {
			throw new StorageException( sprintf( 'FileJobStorageAdapter: cannot create the directory %s.', $dir ) );
		}
	}
}
