<?php
/**
 * File operations that either succeed completely or throw.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Storage;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Atomic renames and streamed copies of large files; WP_Filesystem offers neither.
// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- Failures are turned into exceptions.

/**
 * Disk.
 */
final class Disk {

	/**
	 * Copies a file so that the target is never half-written: the copy is made next to
	 * the target and renamed over it.
	 *
	 * @param string $from Existing file.
	 * @param string $to   Target path (overwritten).
	 * @throws RuntimeException When the copy failed; the target is then unchanged.
	 */
	public static function copy( string $from, string $to ): void {
		$part = dirname( $to ) . '/.nkmr-' . bin2hex( random_bytes( 8 ) ) . '.tmp';

		if ( is_link( $to ) || ! @copy( $from, $part ) || filesize( $part ) !== filesize( $from ) ) {
			@unlink( $part );
			self::fail( $to );
		}

		$stat = @stat( dirname( $to ) );
		@chmod( $part, ( $stat ? $stat['mode'] : 0644 ) & 0000666 );

		if ( ! @rename( $part, $to ) ) {
			@unlink( $part );
			self::fail( $to );
		}

		clearstatcache( true, $to );
	}

	/**
	 * Deletes a file if it exists.
	 *
	 * @param string $path File.
	 */
	public static function delete( string $path ): void {
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
			clearstatcache( true, $path );
		}
	}

	/**
	 * SHA-256 of a file.
	 *
	 * @param string $path File.
	 */
	public static function hash( string $path ): string {
		return is_file( $path ) ? (string) hash_file( 'sha256', $path ) : '';
	}

	/**
	 * Throws.
	 *
	 * @param string $path File that could not be written.
	 * @throws RuntimeException Always.
	 */
	private static function fail( string $path ): never {
		/* translators: %s: file name. */
		throw new RuntimeException( esc_html( sprintf( __( 'The file %s could not be written. Check the free disk space and the file permissions.', 'nakory-media-replacement' ), wp_basename( $path ) ) ) );
	}
}
