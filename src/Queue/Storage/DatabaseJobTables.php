<?php
/**
 * Table definitions of the database storage adapter.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Queue\Storage;

use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use Callismart\DBPrism\Utils\Constraint;
use Callismart\DBPrism\Utils\Table;

/**
 * The two tables DatabaseJobStorageAdapter reads and writes, as DBPrism
 * definitions: the active queue and the failed jobs archive.
 *
 * Applications that manage their own schema (migrations, an installer)
 * can build their tables from these columns and constraints;
 * DatabaseJobStorageAdapter::create_tables() creates them directly.
 */
final class DatabaseJobTables {

	/**
	 * The active queue table.
	 *
	 * @param string $name   Table name, including any prefix.
	 * @param string $prefix Prefix of the constraint names, so two queues in one database don't clash.
	 * @return Table
	 */
	public static function jobs( string $name = 'background_jobs', string $prefix = 'bg_jobs_' ) : Table {
		return Table::make( $name )
			->add_columns( self::jobs_columns() )
			->add_constraints( self::jobs_constraints( $prefix ) );
	}

	/**
	 * The failed jobs archive table.
	 *
	 * @param string $name   Table name, including any prefix.
	 * @param string $prefix Prefix of the constraint names.
	 * @return Table
	 */
	public static function failed( string $name = 'failed_jobs', string $prefix = 'bg_failed_jobs_' ) : Table {
		return Table::make( $name )
			->add_columns( self::failed_columns() )
			->add_constraints( self::failed_constraints( $prefix ) );
	}

	/**
	 * Columns of the active queue table.
	 *
	 * @return Column[]
	 */
	public static function jobs_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment()->required(),
			Column::make( 'job_class' )->type( ColumnType::VARCHAR )->size( 255 )->required(),
			Column::make( 'queue' )->type( ColumnType::VARCHAR )->size( 50 )->default( 'default' )->required(),
			Column::make( 'priority' )->type( ColumnType::INTEGER )->unsigned()->default( 5 )->required(),
			Column::make( 'status' )->type( ColumnType::VARCHAR )->size( 20 )->default( 'pending' )->required(),
			Column::make( 'payload' )->type( ColumnType::JSON )->required(),
			Column::make( 'attempts' )->type( ColumnType::INTEGER )->unsigned()->default( 0 )->required(),
			Column::make( 'max_attempts' )->type( ColumnType::INTEGER )->unsigned()->default( 3 )->required(),
			Column::make( 'available_at' )->type( ColumnType::DATETIME )->required(),
			Column::make( 'started_at' )->type( ColumnType::DATETIME )->default( null ),
			Column::make( 'completed_at' )->type( ColumnType::DATETIME )->default( null ),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
			Column::make( 'result' )->type( ColumnType::JSON )->default( null ),
			Column::make( 'error_message' )->type( ColumnType::TEXT )->default( null ),
		];
	}

	/**
	 * Constraints of the active queue table.
	 *
	 * @param string $prefix Prefix of the constraint names.
	 * @return Constraint[]
	 */
	public static function jobs_constraints( string $prefix = 'bg_jobs_' ) : array {
		return [
			Constraint::primary( "{$prefix}primary" )->on( 'id' ),
			Constraint::index( "{$prefix}idx_queue_status_available" )->on( 'queue', 'status', 'available_at' ),
			Constraint::index( "{$prefix}idx_status" )->on( 'status' ),
			Constraint::index( "{$prefix}idx_started_at" )->on( 'started_at' ),
			Constraint::index( "{$prefix}idx_completed_at" )->on( 'completed_at' ),
		];
	}

	/**
	 * Columns of the failed jobs archive table.
	 *
	 * @return Column[]
	 */
	public static function failed_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment()->required(),
			Column::make( 'job_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'job_class' )->type( ColumnType::VARCHAR )->size( 255 )->required(),
			Column::make( 'queue' )->type( ColumnType::VARCHAR )->size( 50 )->required(),
			Column::make( 'priority' )->type( ColumnType::INTEGER )->unsigned()->default( 5 )->required(),
			Column::make( 'payload' )->type( ColumnType::JSON )->required(),
			Column::make( 'attempts' )->type( ColumnType::INTEGER )->unsigned()->required(),
			Column::make( 'max_attempts' )->type( ColumnType::INTEGER )->unsigned()->required(),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
			Column::make( 'started_at' )->type( ColumnType::DATETIME )->default( null ),
			Column::make( 'completed_at' )->type( ColumnType::DATETIME )->default( null ),
			Column::make( 'result' )->type( ColumnType::JSON )->default( null ),
			Column::make( 'error_message' )->type( ColumnType::TEXT )->default( null ),
			Column::make( 'failed_at' )->type( ColumnType::DATETIME )->required(),
		];
	}

	/**
	 * Constraints of the failed jobs archive table.
	 *
	 * @param string $prefix Prefix of the constraint names.
	 * @return Constraint[]
	 */
	public static function failed_constraints( string $prefix = 'bg_failed_jobs_' ) : array {
		return [
			Constraint::primary( "{$prefix}primary" )->on( 'id' ),
			Constraint::index( "{$prefix}job_id" )->on( 'job_id' ),
			Constraint::index( "{$prefix}failed_at" )->on( 'failed_at' ),
			Constraint::index( "{$prefix}job_class" )->on( 'job_class' ),
			Constraint::index( "{$prefix}attempts" )->on( 'attempts' ),
		];
	}
}
