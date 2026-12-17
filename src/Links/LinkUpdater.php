<?php
/**
 * Updates links in the database after a file got a new extension.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Links;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Values are written back exactly as they were, without the filters of the API; caches are cleaned here.
// phpcs:disable WordPress.DB.PreparedSQL -- Table and column names come from Tables::sources().

/**
 * Link updater.
 */
final class LinkUpdater {

	/**
	 * Character set of the database connection, once known.
	 *
	 * @var string|null
	 */
	private ?string $charset = null;

	/**
	 * Constructor.
	 *
	 * @param Tables $tables Where links are stored.
	 */
	public function __construct(
		private readonly Tables $tables,
	) {}

	/**
	 * Works until the time is up or everything is done.
	 *
	 * @param array<string, string>           $map      Old path => new path.
	 * @param array{source?: int, last?: int} $cursor   Where to go on.
	 * @param float                           $deadline Time to stop (microtime).
	 * @return array{cursor: array{source: int, last: int}, share: float, done: bool, changed: int, skipped: int}
	 */
	public function run( array $map, array $cursor, float $deadline ): array {
		$rewriter = new Rewriter( $map, new UploadUrls() );
		$needles  = $rewriter->needles();
		$changed  = 0;
		$skipped  = 0;

		do {
			$piece = $this->tables->next(
				$cursor,
				function ( array $source ) use ( $needles ): string {
					$texts = $needles;

					// Encoded content of WPBakery cannot be searched by the database.
					if ( 'post' === $source['name'] ) {
						$texts[] = '[vc_raw_';
					}

					return $this->tables->contains( $source, $texts );
				}
			);

			foreach ( $piece['rows'] as $row ) {
				foreach ( $piece['source']['columns'] as $column ) {
					$result = $this->update( $piece['source'], $column, $row, $rewriter );

					$changed += true === $result ? 1 : 0;
					$skipped += false === $result ? 1 : 0;
				}
			}

			$cursor = $piece['cursor'];
		} while ( ! $piece['done'] && microtime( true ) < $deadline );

		return array(
			'cursor'  => $cursor,
			'share'   => $piece['share'],
			'done'    => $piece['done'],
			'changed' => $changed,
			'skipped' => $skipped,
		);
	}

	/**
	 * Updates one value.
	 *
	 * @param array<string, mixed> $source   Source.
	 * @param string               $column   Column.
	 * @param array<string, mixed> $row      Row.
	 * @param Rewriter             $rewriter Rewriter.
	 * @return bool|null True: changed. False: links were found but could not be changed. Null: nothing to do.
	 */
	private function update( array $source, string $column, array $row, Rewriter $rewriter ): ?bool {
		global $wpdb;

		$value = (string) $row[ $column ];

		// A second try when somebody saved the same row in the meantime.
		for ( $try = 0; $try < 2; $try++ ) {
			$new = $rewriter->rewrite( $value );

			if ( $rewriter->skipped ) {
				return false;
			}

			if ( $new === $value ) {
				return null;
			}

			// The value as this connection reads it, also from a table in another character set.
			$charset = $this->charset();
			$sql     = 'UPDATE %i SET %i = %s WHERE %i = %d AND MD5(CONVERT(%i USING ' . $charset . ')) = %s';
			$args    = array( $source['table'], $column, $new, $source['key'], (int) $row['row_key'], $column, md5( $value ) );

			// A connection narrower than the table reads some letters as "?": writing such a
			// value back would lose them, so the row is left as it is and reported.
			if ( 'utf8mb4' !== $charset ) {
				$sql .= ' AND CAST(CONVERT(CONVERT(%i USING ' . $charset . ') USING utf8mb4) AS BINARY) = CAST(CONVERT(%i USING utf8mb4) AS BINARY)';
				array_push( $args, $column, $column );
			}

			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only the charset name (checked by charset(): letters, digits, "_") is in the text, all values are placeholders.
			$done = $wpdb->query( $wpdb->prepare( $sql, ...$args ) );

			if ( $done ) {
				$this->clean( $source['name'], $row );

				return true;
			}

			$current = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %d', $column, $source['table'], $source['key'], (int) $row['row_key'] ) );

			if ( null === $current ) {
				return null;
			}

			$value = (string) $current;
		}

		return false;
	}

	/**
	 * Character set the values arrive in.
	 */
	private function charset(): string {
		global $wpdb;

		$this->charset ??= (string) $wpdb->get_var( 'SELECT @@character_set_connection' );

		return preg_match( '/^\w+$/', $this->charset ) ? $this->charset : 'utf8mb4';
	}

	/**
	 * Cleans the object cache of a changed row.
	 *
	 * @param string               $name Source.
	 * @param array<string, mixed> $row  Row.
	 */
	private function clean( string $name, array $row ): void {
		$id = (int) $row['object_key'];

		switch ( $name ) {
			case 'post':
			case 'post_meta':
				clean_post_cache( $id );
				break;

			case 'term':
			case 'term_meta':
				clean_term_cache( $id );
				wp_cache_delete( $id, 'term_meta' );
				break;

			case 'comment':
			case 'comment_meta':
				clean_comment_cache( $id );
				wp_cache_delete( $id, 'comment_meta' );
				break;

			case 'option':
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( (string) $row['object_key'], 'options' );
				break;

			case 'user_meta':
				clean_user_cache( $id );
				wp_cache_delete( $id, 'user_meta' );
				break;
		}
	}
}
