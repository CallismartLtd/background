<?php
/**
 * Base exception of the package.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Exceptions;

use RuntimeException;

/**
 * Thrown for failures of the queue, its storage, the scheduler or the worker.
 */
class BackgroundException extends RuntimeException {}
