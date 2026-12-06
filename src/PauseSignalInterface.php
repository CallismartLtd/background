<?php
/**
 * Pause signal contract.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background;

/**
 * Tells BackgroundRunner and QueueWorker to hold background work, for
 * example while the application is being updated or in maintenance.
 *
 * reason() is checked before a run and between tasks and jobs, so keep it
 * cheap (a flag file, a cached setting). Work in progress is never cut off:
 * the current task or job finishes, the rest stays due.
 */
interface PauseSignalInterface {

	/**
	 * An operator paused background work (maintenance mode).
	 */
	public const REASON_PAUSED = 'paused';

	/**
	 * The application is being updated.
	 */
	public const REASON_UPDATING = 'updating';

	/**
	 * The code on disk changed under this process; it should exit and be restarted.
	 */
	public const REASON_CHANGED = 'changed';

	/**
	 * Why background work must hold, or null to carry on.
	 *
	 * @return string|null One of the REASON_* constants, or your own reason.
	 */
	public function reason() : ?string;
}
