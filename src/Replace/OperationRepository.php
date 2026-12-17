<?php
/**
 * Storage of operations: the log.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Replace;

use Nakory\MediaReplacement\Core\Schema;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own table; the state must always be current.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Table names and lists of placeholders only.

/**
 * Operation repository.
 */
final class OperationRepository {

	/**
	 * Saves an operation.
	 *
	 * @param Operation $operation Operation; gets its ID when it is new.
	 * @throws RuntimeException When the database refuses.
	 */
	public function save( Operation $operation ): void {
		global $wpdb;

		$now                   = current_time( 'mysql', true );
		$operation->updated_at = $now;

		if ( 0 === $operation->id ) {
			$operation->created_at = $now;
			$saved                 = $wpdb->insert( Schema::operations(), $operation->to_row() );
			$operation->id         = (int) $wpdb->insert_id;
		} else {
			$saved = $wpdb->update( Schema::operations(), $operation->to_row(), array( 'id' => $operation->id ) );
		}

		if ( false === $saved ) {
			throw new RuntimeException( esc_html__( 'The database did not accept the data of the replacement.', 'nakory-media-replacement' ) );
		}
	}

	/**
	 * Finds an operation.
	 *
	 * @param int $id Operation ID.
	 */
	public function get( int $id ): ?Operation {
		global $wpdb;

		$table = Schema::operations();
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A );

		return is_array( $row ) ? Operation::from_row( $row ) : null;
	}

	/**
	 * Unfinished operation of any of the attachments.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	public function running( array $ids ): ?Operation {
		global $wpdb;

		$table = Schema::operations();
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'running' AND attachment_id IN ({$marks}) ORDER BY id LIMIT 1", $table, ...$ids ), ARRAY_A );

		return is_array( $row ) ? Operation::from_row( $row ) : null;
	}

	/**
	 * Operations in a status that were not touched for a while.
	 *
	 * @param string $status Status.
	 * @param int    $age    Seconds since the last change.
	 * @return Operation[]
	 */
	public function idle( string $status, int $age ): array {
		global $wpdb;

		$table = Schema::operations();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND updated_at < %s ORDER BY id LIMIT 50', $table, $status, gmdate( 'Y-m-d H:i:s', time() - $age ) ), ARRAY_A );

		return array_map( Operation::from_row( ... ), (array) $rows );
	}

	/**
	 * Operations for the log.
	 *
	 * @param array{search?: string, type?: string, status?: string, user?: int} $filters Filters.
	 * @param int                                                                $page    Page, from 1.
	 * @param int                                                                $size    Rows on a page.
	 * @return array{items: Operation[], total: int}
	 */
	public function query( array $filters, int $page, int $size ): array {
		global $wpdb;

		$table  = Schema::operations();
		$where  = array( "status IN ('running', 'done', 'failed')" );
		$values = array();

		if ( ! empty( $filters['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$where[] = '(old_name LIKE %s OR new_name LIKE %s)';
			array_push( $values, $like, $like );
		}

		foreach ( array( 'type', 'status' ) as $column ) {
			if ( ! empty( $filters[ $column ] ) ) {
				$where[]  = "{$column} = %s";
				$values[] = $filters[ $column ];
			}
		}

		if ( ! empty( $filters['user'] ) ) {
			$where[]  = 'user_id = %d';
			$values[] = (int) $filters['user'];
		}

		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- The condition is made of the fixed texts above, all values are placeholders.
		$where = implode( ' AND ', $where );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $table, ...$values ) );

		array_push( $values, $size, max( 0, $page - 1 ) * $size );

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $table, ...$values ), ARRAY_A );
		// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'items' => array_map( Operation::from_row( ... ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Users found in the log.
	 *
	 * @return int[]
	 */
	public function users(): array {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i WHERE user_id > 0 LIMIT 200', Schema::operations() ) ) );
	}

	/**
	 * Deletes an operation that never started.
	 *
	 * @param int $id Operation ID.
	 */
	public function delete( int $id ): void {
		global $wpdb;

		$wpdb->delete( Schema::operations(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Runs a callback while nobody else works on the same thing. The database releases
	 * the lock by itself when the process dies.
	 *
	 * @template T
	 * @param string        $name     Name of the lock.
	 * @param callable(): T $callback Work.
	 * @return T|null Null when somebody else holds the lock.
	 */
	public function locked( string $name, callable $callback ): mixed {
		global $wpdb;

		$lock = 'nkmr_' . md5( DB_NAME . $wpdb->prefix . $name );

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return null;
		}

		try {
			return $callback();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
