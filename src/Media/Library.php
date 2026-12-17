<?php
/**
 * Attachments and the files behind them.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Media;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what WordPress knows about the files of an attachment. Every path that leaves
 * this class lies inside the uploads folder.
 */
final class Library {

	/** Metadata with the name of one more file next to the attached one. */
	private const COMPANIONS = array( 'original_image', 'source_image', 'animated_video', 'animated_video_poster', 'thumb' );

	private const META = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' );

	/**
	 * Constructor.
	 *
	 * @param FileIndex $index Names the plugin looks after.
	 */
	public function __construct(
		private readonly FileIndex $index,
	) {}

	/**
	 * Absolute path of a file in the uploads folder.
	 *
	 * @param string $relative Path relative to the uploads folder.
	 * @return string Empty when the path would leave the folder.
	 */
	public static function absolute( string $relative ): string {
		$relative = ltrim( wp_normalize_path( $relative ), '/' );

		if ( '' === $relative || 0 !== validate_file( $relative ) || str_contains( $relative, "\0" ) ) {
			return '';
		}

		$base = wp_normalize_path( (string) wp_get_upload_dir()['basedir'] );
		$path = $base . '/' . $relative;

		// A symbolic link inside the folder must not lead out of it.
		$real_base = realpath( $base );
		$real_dir  = realpath( dirname( $path ) );

		if ( false !== $real_dir && false !== $real_base ) {
			$real_base = trailingslashit( wp_normalize_path( $real_base ) );

			if ( ! str_starts_with( trailingslashit( wp_normalize_path( $real_dir ) ), $real_base ) ) {
				return '';
			}
		}

		return is_link( $path ) ? '' : $path;
	}

	/**
	 * Public URL of a file in the uploads folder.
	 *
	 * @param string $relative Path relative to the uploads folder.
	 */
	public static function url( string $relative ): string {
		return set_url_scheme( wp_get_upload_dir()['baseurl'] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $relative ) ) ) );
	}

	/**
	 * Path of the attached file, relative to the uploads folder.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string Empty when the file is elsewhere (or there is none).
	 */
	public function main( int $attachment_id ): string {
		$base = trailingslashit( wp_normalize_path( (string) wp_get_upload_dir()['basedir'] ) );
		$file = wp_normalize_path( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );

		if ( str_starts_with( $file, $base ) ) {
			$file = substr( $file, strlen( $base ) );
		}

		return '' !== self::absolute( $file ) ? ltrim( $file, '/' ) : '';
	}

	/**
	 * Checks that the file of an attachment can be replaced.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return true|WP_Error
	 */
	public function check( int $attachment_id ): true|WP_Error {
		$main = $this->main( $attachment_id );
		$path = '' !== $main ? self::absolute( $main ) : '';

		if ( '' === $path || ! is_file( $path ) ) {
			return new WP_Error( 'nkmr_missing', __( 'The current file is not in the uploads folder of this site, so it cannot be replaced.', 'nakory-media-replacement' ), array( 'status' => 409 ) );
		}

		if ( ! wp_is_writable( dirname( $path ) ) || ! wp_is_writable( $path ) ) {
			return new WP_Error( 'nkmr_not_writable', __( 'The server may not write to the folder of this file. Check the file permissions.', 'nakory-media-replacement' ), array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * Attachments that share the same file: translations made by WPML or Polylang.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[] The attachment itself comes first.
	 */
	public function group( int $attachment_id ): array {
		global $wpdb;

		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );

		if ( '' === $file ) {
			return array( $attachment_id );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact lookup, must be current.
		$ids = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s ORDER BY post_id", $file ) );

		$group = array( $attachment_id );

		foreach ( $ids as $row ) {
			// The comparison of the database ignores letter case, file names do not.
			if ( $row->meta_value === $file ) {
				$group[] = (int) $row->post_id;
			}
		}

		return array_values( array_unique( $group ) );
	}

	/**
	 * Files of an attachment that exist on the disk.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, FileEntry> Path => entry.
	 */
	public function files( int $attachment_id ): array {
		$main = $this->main( $attachment_id );

		if ( '' === $main ) {
			return array();
		}

		$dir    = dirname( $main );
		$dir    = '.' === $dir ? '' : $dir . '/';
		$meta   = wp_get_attachment_metadata( $attachment_id, true );
		$meta   = is_array( $meta ) ? $meta : array();
		$backup = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$found  = array( $main => new FileEntry( $main, 'full', FileEntry::MAIN ) );

		$add = static function ( mixed $name, string $key, string $role ) use ( &$found, $dir ): void {
			if ( is_string( $name ) && '' !== $name ) {
				$path             = $dir . wp_basename( $name );
				$found[ $path ] ??= new FileEntry( $path, $key, $role );
			}
		};

		foreach ( self::COMPANIONS as $companion ) {
			$add( $meta[ $companion ] ?? '', 'original_image' === $companion ? 'full' : $companion, FileEntry::PART );
		}

		foreach ( (array) ( $meta['sizes'] ?? array() ) as $key => $size ) {
			$add( is_array( $size ) ? ( $size['file'] ?? '' ) : '', (string) $key, FileEntry::PART );
		}

		// "medium-orig", "medium-1700000000": what the WordPress image editor keeps.
		foreach ( is_array( $backup ) ? $backup : array() as $key => $size ) {
			$add( is_array( $size ) ? ( $size['file'] ?? '' ) : '', (string) preg_replace( '/-(?:orig|\d+)$/', '', (string) $key ), FileEntry::PART );
		}

		foreach ( $this->index->of( $this->group( $attachment_id ) ) as $row ) {
			if ( FileIndex::ALIAS === $row['kind'] ) {
				$found[ $row['path'] ] ??= new FileEntry( $row['path'], $row['size_key'], FileEntry::ALIAS );
			}
		}

		foreach ( array_keys( $found ) as $path ) {
			foreach ( array( '.webp', '.avif' ) as $suffix ) {
				$extra             = $path . $suffix;
				$found[ $extra ] ??= new FileEntry( $extra, '', FileEntry::EXTRA );
			}
		}

		return array_filter(
			$found,
			static function ( FileEntry $entry ): bool {
				$path = self::absolute( $entry->path );

				return '' !== $path && is_file( $path );
			}
		);
	}

	/**
	 * Everything WordPress stores about the file, to bring it back later.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, mixed>
	 */
	public function snapshot( int $attachment_id ): array {
		$meta = array();

		foreach ( self::META as $key ) {
			$meta[ $key ] = metadata_exists( 'post', $attachment_id, $key ) ? get_post_meta( $attachment_id, $key, true ) : null;
		}

		return array(
			'mime' => (string) get_post_mime_type( $attachment_id ),
			'meta' => $meta,
		);
	}

	/**
	 * Writes a snapshot to an attachment and to the ones that share its file.
	 *
	 * @param int[]                $ids      Attachment IDs.
	 * @param array<string, mixed> $snapshot Snapshot.
	 */
	public function apply( array $ids, array $snapshot ): void {
		foreach ( $ids as $id ) {
			foreach ( self::META as $key ) {
				$value = $snapshot['meta'][ $key ] ?? null;

				if ( null === $value ) {
					delete_post_meta( $id, $key );
				} else {
					update_post_meta( $id, $key, wp_slash( $value ) );
				}
			}

			$this->touch( $id, (string) $snapshot['mime'] );
		}
	}

	/**
	 * Points attachments to a file and sets their MIME type.
	 *
	 * @param int[]  $ids  Attachment IDs.
	 * @param string $path Path relative to the uploads folder.
	 * @param string $mime MIME type.
	 */
	public function attach( array $ids, string $path, string $mime ): void {
		foreach ( $ids as $id ) {
			update_post_meta( $id, '_wp_attached_file', wp_slash( $path ) );
			delete_post_meta( $id, '_wp_attachment_backup_sizes' );
			$this->touch( $id, $mime );
		}
	}

	/**
	 * Sets the MIME type and the date of change. The text fields of the attachment are
	 * not touched (wp_update_post() would filter them again).
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $mime MIME type.
	 */
	private function touch( int $id, string $mime ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above; the cache is cleaned below.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_mime_type'    => $mime,
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			array( 'ID' => $id )
		);

		clean_attachment_cache( $id );
	}
}
