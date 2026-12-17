<?php
/**
 * Sends requests for old file names to the current file.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Frontend;

use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Media\FileIndex;
use Nakory\MediaReplacement\Media\Library;

defined( 'ABSPATH' ) || exit;

/**
 * Redirects of files whose extension changed. The web server hands a request over to
 * WordPress only when the file does not exist, so existing files cost nothing.
 */
final class Redirects implements Hookable {

	/**
	 * Constructor.
	 *
	 * @param FileIndex $index File names.
	 */
	public function __construct(
		private readonly FileIndex $index,
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'handle' ), 2 );
	}

	/**
	 * Answers a request for an old file name.
	 */
	public function handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		if ( ! in_array( $method, array( 'get', 'head' ), true ) || ! FileIndex::has_files() ) {
			return;
		}

		// Compared with stored names only; sanitizing would change names in other alphabets.
		$target = $this->target( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above.

		if ( '' === $target ) {
			return;
		}

		// A browser must ask again next time: after a rollback the old name is back.
		nocache_headers();

		// The address is built from the uploads folder of this site, which may be on a CDN.
		wp_redirect( $target, 301, 'Nakory Media Replacement' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- See above.
		exit;
	}

	/**
	 * Address of the current file for a requested one.
	 *
	 * @param string $uri Requested path, with the query.
	 * @return string Empty when the request is not for an old name.
	 */
	public function target( string $uri ): string {
		$path = rawurldecode( (string) strtok( $uri, '?#' ) );
		$base = trailingslashit( (string) wp_parse_url( (string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) );

		if ( ! str_starts_with( $path, $base ) ) {
			return '';
		}

		$path = substr( $path, strlen( $base ) );
		$row  = $this->index->find( array( $path ) )[ $path ] ?? null;

		if ( ! $row || FileIndex::REDIRECT !== $row['kind'] || '' === $row['target'] ) {
			return '';
		}

		$old = Library::absolute( $path );
		$new = Library::absolute( $row['target'] );

		return '' !== $new && is_file( $new ) && ! is_file( $old ) ? Library::url( $row['target'] ) . '?ver=' . $row['stamp'] : '';
	}
}
