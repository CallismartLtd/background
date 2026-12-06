<?php
/**
 * Storage failure.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Exceptions;

/**
 * Thrown when a storage adapter cannot read or write jobs.
 */
class StorageException extends BackgroundException {}
