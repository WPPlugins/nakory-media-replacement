<?php
/**
 * Where links are stored: the tables of WordPress.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Links;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Bulk reading of all rows, must be current.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Table and column names come from sources() below.

/**
 * Reads the tables piece by piece, so a request never works longer than it may.
 *
 * Every editor ends up here: Gutenberg, the classic editor, Divi and WPBakery in the post
 * content; Elementor, ACF, Beaver Builder, Bricks and Divi settings in the meta tables;
 * widgets, the customizer, theme settings and ACF option pages in the options.
 */
final class Tables {

	/**
	 * Sources in the order they are read.
	 *
	 * @return array<int, array{name: string, table: string, key: string, object: string, label: string, columns: string[], where: string, step: int}>
	 */
	public function sources(): array {
		global $wpdb;

		$sources = array(
			$this->source( 'post', $wpdb->posts, 'ID', 'ID', 'post_title', array( 'post_content', 'post_excerpt', 'post_content_filtered' ), '1=1', 1000 ),
			$this->source( 'post_meta', $wpdb->postmeta, 'meta_id', 'post_id', 'meta_key', array( 'meta_value' ), "meta_key NOT IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes')", 10000 ),
			$this->source( 'term', $wpdb->term_taxonomy, 'term_taxonomy_id', 'term_id', 'taxonomy', array( 'description' ), '1=1', 5000 ),
			$this->source( 'term_meta', $wpdb->termmeta, 'meta_id', 'term_id', 'meta_key', array( 'meta_value' ), '1=1', 10000 ),
			$this->source( 'comment', $wpdb->comments, 'comment_ID', 'comment_ID', 'comment_type', array( 'comment_content' ), '1=1', 5000 ),
			$this->source( 'comment_meta', $wpdb->commentmeta, 'meta_id', 'comment_id', 'meta_key', array( 'meta_value' ), '1=1', 10000 ),
			$this->source( 'option', $wpdb->options, 'option_id', 'option_name', 'option_name', array( 'option_value' ), "option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND option_name NOT LIKE 'nkmr\\_%' AND option_name <> 'cron'", 1000 ),
		);

		// Users are shared by all sites of a network.
		if ( ! is_multisite() ) {
			$sources[] = $this->source( 'user_meta', $wpdb->usermeta, 'umeta_id', 'user_id', 'meta_key', array( 'meta_value' ), "meta_key <> 'session_tokens'", 10000 );
		}

		return $sources;
	}

	/**
	 * Reads the next piece.
	 *
	 * @param array{source?: int, last?: int}        $cursor Where to go on (empty: from the beginning).
	 * @param callable(array<string, mixed>): string $condition Gives the condition rows of a source must meet.
	 * @return array{source: array<string, mixed>|null, rows: array<int, array<string, string>>, cursor: array{source: int, last: int}, share: float, done: bool}
	 */
	public function next( array $cursor, callable $condition ): array {
		global $wpdb;

		$sources = $this->sources();
		$index   = (int) ( $cursor['source'] ?? 0 );
		$last    = (int) ( $cursor['last'] ?? 0 );
		$source  = $sources[ $index ] ?? null;

		if ( null === $source ) {
			return array(
				'source' => null,
				'rows'   => array(),
				'cursor' => array(
					'source' => $index,
					'last'   => 0,
				),
				'share'  => 1.0,
				'done'   => true,
			);
		}

		$table = $source['table'];
		$key   = $source['key'];

		// IDs may have large gaps: a piece is a number of rows, not a range of IDs.
		$end = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(piece.id) FROM (SELECT %i AS id FROM %i WHERE %i > %d ORDER BY %i LIMIT %d) AS piece', $key, $table, $key, $last, $key, $source['step'] ) );
		$max = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(%i) FROM %i', $key, $table ) );

		$rows = array();

		if ( $end > 0 ) {
			$columns = implode( ', ', $source['columns'] );
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Names come from sources(), values are prepared.
			$rows = $wpdb->get_results(
				"SELECT {$key} AS row_key, {$source['object']} AS object_key, {$source['label']} AS label, {$columns} FROM {$table}"
				. $wpdb->prepare( " WHERE {$key} > %d AND {$key} <= %d", $last, $end )
				. " AND {$source['where']} AND (" . $condition( $source ) . ") ORDER BY {$key}",
				ARRAY_A
			);
		}

		$over = 0 === $end || $end >= $max;

		return array(
			'source' => $source,
			'rows'   => (array) $rows,
			'cursor' => array(
				'source' => $over ? $index + 1 : $index,
				'last'   => $over ? 0 : $end,
			),
			'share'  => ( $index + ( $over ? 1 : $end / max( 1, $max ) ) ) / count( $sources ),
			'done'   => $over && count( $sources ) === $index + 1,
		);
	}

	/**
	 * Condition: one of the columns contains one of the texts.
	 *
	 * @param array<string, mixed> $source  Source.
	 * @param string[]             $needles Texts.
	 */
	public function contains( array $source, array $needles ): string {
		global $wpdb;

		$parts = array();

		foreach ( $source['columns'] as $column ) {
			foreach ( $needles as $needle ) {
				$parts[] = $wpdb->prepare( "{$column} LIKE %s", '%' . $wpdb->esc_like( $needle ) . '%' );
			}
		}

		return $parts ? implode( ' OR ', $parts ) : '1=0';
	}

	/**
	 * Description of a table.
	 *
	 * @param string   $name    Name of the source.
	 * @param string   $table   Table.
	 * @param string   $key     Primary key.
	 * @param string   $owner   Column with the object the row belongs to.
	 * @param string   $label   Column that says what the row is.
	 * @param string[] $columns Columns with content.
	 * @param string   $where   Condition.
	 * @param int      $step    Rows in one piece.
	 * @return array{name: string, table: string, key: string, object: string, label: string, columns: string[], where: string, step: int}
	 */
	private function source( string $name, string $table, string $key, string $owner, string $label, array $columns, string $where, int $step ): array {
		return array(
			'name'    => $name,
			'table'   => $table,
			'key'     => $key,
			'object'  => $owner,
			'label'   => $label,
			'columns' => $columns,
			'where'   => $where,
			'step'    => $step,
		);
	}
}
