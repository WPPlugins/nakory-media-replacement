<?php
/**
 * Finds where a file is used.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Links;

use Nakory\MediaReplacement\Media\FileEntry;
use Nakory\MediaReplacement\Media\Library;

defined( 'ABSPATH' ) || exit;

/**
 * Usage of an attachment: by the address of its files and by its ID.
 */
final class Usage {

	/** Meta keys that hold attachment IDs. */
	private const ID_KEYS = array( '_thumbnail_id', '_product_image_gallery', 'thumbnail_id' );

	/** Options that hold an attachment ID. */
	private const ID_OPTIONS = array( 'site_icon', 'site_logo' );

	/** Shortcode attributes with attachment IDs: galleries, WPBakery, Divi. */
	private const ATTRIBUTES = 'image|images|ids|gallery_ids|include|img_id|bg_image';

	/**
	 * Constructor.
	 *
	 * @param Tables  $tables  Where links are stored.
	 * @param Library $library Attachments.
	 */
	public function __construct(
		private readonly Tables $tables,
		private readonly Library $library,
	) {}

	/**
	 * Searches until the time is up or everything is read.
	 *
	 * @param int                             $attachment_id Attachment ID.
	 * @param array{source?: int, last?: int} $cursor        Where to go on.
	 * @param float                           $deadline      Time to stop (microtime).
	 * @return array{items: array<int, array<string, string>>, cursor: array{source: int, last: int}, share: float, done: bool}
	 */
	public function run( int $attachment_id, array $cursor, float $deadline ): array {
		$ids   = $this->library->group( $attachment_id );
		$paths = array();

		foreach ( $this->library->files( $attachment_id ) as $entry ) {
			if ( FileEntry::EXTRA !== $entry->role ) {
				$paths[ $entry->path ] = $entry->path;
			}
		}

		$finder = new Rewriter( $paths, new UploadUrls() );
		$items  = array();

		do {
			$piece = $this->tables->next( $cursor, fn( array $source ): string => $this->condition( $source, $ids, $finder->needles() ) );

			foreach ( $piece['rows'] as $row ) {
				$item = $this->is_used( $piece['source'], $row, $ids, $finder ) ? $this->describe( $piece['source']['name'], $row, $ids ) : null;

				if ( $item ) {
					$items[ $item['key'] ] = $item;
				}
			}

			$cursor = $piece['cursor'];
		} while ( ! $piece['done'] && microtime( true ) < $deadline );

		return array(
			'items'  => array_values( $items ),
			'cursor' => $cursor,
			'share'  => $piece['share'],
			'done'   => $piece['done'],
		);
	}

	/**
	 * Condition for rows that may use the file.
	 *
	 * @param array<string, mixed> $source  Source.
	 * @param int[]                $ids     Attachment IDs.
	 * @param string[]             $needles File names.
	 */
	private function condition( array $source, array $ids, array $needles ): string {
		global $wpdb;

		$column = $source['columns'][0];
		$parts  = array( $this->tables->contains( $source, $needles ) );

		// phpcs:disable WordPress.DB.PreparedSQL -- Column names come from Tables::sources().
		if ( 'post' === $source['name'] ) {
			// Encoded content of WPBakery is decoded and searched in is_used().
			$parts[] = "{$column} LIKE '%[vc\\_raw\\_%'";
		}

		foreach ( $ids as $id ) {
			switch ( $source['name'] ) {
				case 'post':
					$parts[] = $wpdb->prepare( "{$column} LIKE %s", '%wp-image-' . $id . '%' );
					$parts[] = $wpdb->prepare( "{$column} REGEXP %s", '(' . self::ATTRIBUTES . ')="([0-9]+ ?, ?)*' . $id . '[^0-9]' );
					$parts[] = $wpdb->prepare( "({$column} LIKE %s AND {$column} REGEXP %s)", '%":"field\_%', '[:,[]"?' . $id . '[^0-9]' );
					break;

				case 'post_meta':
				case 'term_meta':
				case 'user_meta':
					$parts[] = $wpdb->prepare( "{$column} = %s", (string) $id );
					$parts[] = $wpdb->prepare( "{$column} LIKE %s", '%"' . $id . '"%' );
					$parts[] = $wpdb->prepare( "(meta_key = '_product_image_gallery' AND FIND_IN_SET(%s, {$column}))", (string) $id );
					break;

				case 'option':
					$parts[] = $wpdb->prepare( "(option_name IN ('site_icon', 'site_logo') AND {$column} = %s)", (string) $id );
					$parts[] = $wpdb->prepare( "(option_name LIKE %s AND ({$column} = %s OR {$column} LIKE %s))", 'options\_%', (string) $id, '%"' . $id . '"%' );
					$parts[] = $wpdb->prepare( "(option_name LIKE %s AND {$column} LIKE %s)", 'theme\_mods\_%', '%"custom_logo";i:' . $id . ';%' );
					break;
			}
		}
		// phpcs:enable

		return implode( ' OR ', $parts );
	}

	/**
	 * Whether a row really uses the file.
	 *
	 * @param array<string, mixed> $source Source.
	 * @param array<string, mixed> $row    Row.
	 * @param int[]                $ids    Attachment IDs.
	 * @param Rewriter             $finder Finds addresses.
	 */
	private function is_used( array $source, array $row, array $ids, Rewriter $finder ): bool {
		foreach ( $source['columns'] as $column ) {
			$finder->rewrite( (string) $row[ $column ] );

			if ( $finder->found > 0 || $finder->skipped ) {
				return true;
			}
		}

		$value = (string) $row[ $source['columns'][0] ];
		$any   = '(?:' . implode( '|', $ids ) . ')';

		switch ( $source['name'] ) {
			case 'post':
				return 1 === preg_match( '~wp-image-' . $any . '\b|\b(?:' . self::ATTRIBUTES . ')="(?:\d+\s*,\s*)*' . $any . '\b~', $value )
					// A field of an ACF block: the value, then the key of the field.
					|| 1 === preg_match( '~"([\w\-]+)":(?:"?' . $any . '"?|\[[^\]]*\b' . $any . '\b[^\]]*\]),"_\1":"field_~', $value );

			case 'post_meta':
			case 'term_meta':
			case 'user_meta':
				if ( in_array( $row['label'], self::ID_KEYS, true ) ) {
					return array() !== array_intersect( array_map( 'intval', explode( ',', $value ) ), $ids );
				}

				// ACF stores the key of the field next to its value.
				$reference = get_metadata( substr( $source['name'], 0, -5 ), (int) $row['object_key'], '_' . $row['label'], true );

				return $this->is_media_field( $reference );

			case 'option':
				$name = (string) $row['object_key'];

				return in_array( $name, self::ID_OPTIONS, true )
					|| str_starts_with( $name, 'theme_mods_' )
					|| $this->is_media_field( get_option( '_' . $name ) );
		}

		return false;
	}

	/**
	 * Whether a reference belongs to an ACF field that holds files.
	 *
	 * @param mixed $reference Field key.
	 */
	private function is_media_field( mixed $reference ): bool {
		if ( ! is_string( $reference ) || ! str_starts_with( $reference, 'field_' ) || ! function_exists( 'acf_get_field' ) ) {
			return false;
		}

		$field = acf_get_field( $reference );

		return is_array( $field ) && in_array( $field['type'] ?? '', array( 'image', 'file', 'gallery' ), true );
	}

	/**
	 * Describes a place for people. Titles of things the user may not edit are not shown.
	 *
	 * @param string               $name Source.
	 * @param array<string, mixed> $row  Row.
	 * @param int[]                $ids  Attachment IDs.
	 * @return array{key: string, title: string, kind: string, url: string}|null
	 */
	private function describe( string $name, array $row, array $ids ): ?array {
		$id = (int) $row['object_key'];

		switch ( $name ) {
			case 'post':
			case 'post_meta':
				$post = get_post( $id );

				if ( ! $post || in_array( $post->ID, $ids, true ) || 'revision' === $post->post_type ) {
					return null;
				}

				$type = get_post_type_object( $post->post_type );
				$own  = current_user_can( 'edit_post', $post->ID );

				return array(
					'key'   => 'post-' . $post->ID,
					'title' => $own ? html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) : __( 'No access', 'nakory-media-replacement' ),
					'kind'  => $type ? $type->labels->singular_name : $post->post_type,
					'url'   => $own ? (string) get_edit_post_link( $post, 'raw' ) : '',
				);

			case 'term':
			case 'term_meta':
				$term = get_term( $id );
				$own  = $term instanceof \WP_Term && current_user_can( 'edit_term', $term->term_id );

				return array(
					'key'   => 'term-' . $id,
					'title' => $own ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : __( 'No access', 'nakory-media-replacement' ),
					'kind'  => __( 'Category or tag', 'nakory-media-replacement' ),
					'url'   => $own ? (string) get_edit_term_link( $term ) : '',
				);

			case 'comment':
			case 'comment_meta':
				$own = current_user_can( 'edit_comment', $id );

				return array(
					'key'   => 'comment-' . $id,
					'title' => '#' . $id,
					'kind'  => __( 'Comment', 'nakory-media-replacement' ),
					'url'   => $own ? admin_url( 'comment.php?action=editcomment&c=' . $id ) : '',
				);

			case 'option':
				return array(
					'key'   => 'option-' . $row['object_key'],
					'title' => current_user_can( 'manage_options' ) ? (string) $row['object_key'] : __( 'No access', 'nakory-media-replacement' ),
					'kind'  => __( 'Site settings', 'nakory-media-replacement' ),
					'url'   => '',
				);
		}

		$own = current_user_can( 'edit_user', $id );

		return array(
			'key'   => 'user-' . $id,
			'title' => $own ? (string) get_the_author_meta( 'display_name', $id ) : __( 'No access', 'nakory-media-replacement' ),
			'kind'  => __( 'User', 'nakory-media-replacement' ),
			'url'   => $own ? (string) get_edit_user_link( $id ) : '',
		);
	}
}
