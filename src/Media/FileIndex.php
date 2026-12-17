<?php
/**
 * Names of the files of replaced attachments: current ones, aliases, old addresses.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Media;

use Nakory\MediaReplacement\Core\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The "files" table.
 *
 * - live:     a current file WordPress knows about;
 * - alias:    a copy under an old name (the image size "photo-300x200.jpg" became
 *             "photo-300x250.jpg", but links to the old name must show the new file);
 * - redirect: an old name that is gone (the extension changed); requests go to "target".
 */
final class FileIndex {

	public const LIVE = 'live';

	public const ALIAS = 'alias';

	public const REDIRECT = 'redirect';

	/** Autoloaded flag: without replaced files the front end does nothing at all. */
	public const FLAG = 'nkmr_has_files';

	/**
	 * Rows already looked up for the screens of this request, null for none.
	 *
	 * @var array<string, array{path: string, attachment_id: int, size_key: string, kind: string, target: string, stamp: int}|null>
	 */
	private array $seen = array();

	/**
	 * Rows of attachments.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<int, array{path: string, attachment_id: int, size_key: string, kind: string, target: string, stamp: int}>
	 */
	public function of( array $ids ): array {
		global $wpdb;

		$table = Schema::files();
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Own table, placeholders built above.
		$rows = $ids ? $wpdb->get_results( $wpdb->prepare( "SELECT path, attachment_id, size_key, kind, target, stamp FROM %i WHERE attachment_id IN ({$marks}) ORDER BY id", $table, ...$ids ), ARRAY_A ) : array();

		return array_map( $this->row( ... ), (array) $rows );
	}

	/**
	 * Rows of file names.
	 *
	 * @param string[] $paths Paths relative to the uploads folder.
	 * @return array<string, array{path: string, attachment_id: int, size_key: string, kind: string, target: string, stamp: int}> Path => row.
	 */
	public function find( array $paths ): array {
		global $wpdb;

		$table = Schema::files();
		$found = array();

		foreach ( array_chunk( array_unique( $paths ), 200 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Own table, placeholders built above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT path, attachment_id, size_key, kind, target, stamp FROM %i WHERE path_hash IN ({$marks})", $table, ...array_map( 'md5', $chunk ) ), ARRAY_A );

			foreach ( (array) $rows as $row ) {
				$found[ $row['path'] ] = $this->row( $row );
			}
		}

		return $found;
	}

	/**
	 * Like find(), but remembers the answers for the rest of the request: pages and
	 * screens ask for the same files again and again. Not for the replacement itself,
	 * which must always see the current rows.
	 *
	 * @param string[] $paths Paths relative to the uploads folder.
	 * @return array<string, array{path: string, attachment_id: int, size_key: string, kind: string, target: string, stamp: int}> Path => row.
	 */
	public function lookup( array $paths ): array {
		$missing = array_values( array_filter( array_unique( $paths ), fn( string $path ): bool => ! array_key_exists( $path, $this->seen ) ) );

		if ( $missing ) {
			// Found rows first: "+" keeps them over the empty answers.
			$this->seen = $this->find( $missing ) + array_fill_keys( $missing, null ) + $this->seen;
		}

		return array_filter( array_intersect_key( $this->seen, array_flip( $paths ) ) );
	}

	/**
	 * Replaces all rows of an attachment.
	 *
	 * @param int[]                                                                $ids   Attachment and the ones that share its file.
	 * @param array<string, array{size_key: string, kind: string, target: string}> $rows  Path => data.
	 * @param int                                                                  $stamp Version mark of the current files.
	 */
	public function replace( array $ids, array $rows, int $stamp ): void {
		global $wpdb;

		$this->seen = array();

		$this->forget( $ids );

		foreach ( $rows as $path => $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
			$wpdb->replace(
				Schema::files(),
				array(
					'path_hash'     => md5( $path ),
					'path'          => $path,
					'attachment_id' => $ids[0],
					'size_key'      => $row['size_key'],
					'kind'          => $row['kind'],
					'target'        => $row['target'],
					'stamp'         => $stamp,
				),
				array( '%s', '%s', '%d', '%s', '%s', '%s', '%d' )
			);
		}

		update_option( self::FLAG, 1, true );
	}

	/**
	 * Removes the rows of attachments.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	public function forget( array $ids ): void {
		global $wpdb;

		$this->seen = array();

		foreach ( $ids as $id ) {
			$wpdb->delete( Schema::files(), array( 'attachment_id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		}
	}

	/**
	 * Gives the rows of an attachment to another one that shares its file.
	 *
	 * @param int $from Attachment that goes away.
	 * @param int $to   Attachment that stays.
	 */
	public function hand_over( int $from, int $to ): void {
		global $wpdb;

		$this->seen = array();

		$wpdb->update( Schema::files(), array( 'attachment_id' => $to ), array( 'attachment_id' => $from ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	}

	/**
	 * Whether the site has replaced files.
	 */
	public static function has_files(): bool {
		return (bool) get_option( self::FLAG );
	}

	/**
	 * Switches the front end off again when no replaced file is left.
	 */
	public function refresh_flag(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table, must be current.
		if ( self::has_files() && null === $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', Schema::files() ) ) ) {
			update_option( self::FLAG, 0, true );
		}
	}

	/**
	 * Row with the right types.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return array{path: string, attachment_id: int, size_key: string, kind: string, target: string, stamp: int}
	 */
	private function row( array $row ): array {
		return array(
			'path'          => (string) $row['path'],
			'attachment_id' => (int) $row['attachment_id'],
			'size_key'      => (string) $row['size_key'],
			'kind'          => (string) $row['kind'],
			'target'        => (string) $row['target'],
			'stamp'         => (int) $row['stamp'],
		);
	}
}
