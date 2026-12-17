<?php
/**
 * Adds a version mark to the addresses of replaced files on the pages of the site.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Frontend;

use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Links\UploadUrls;
use Nakory\MediaReplacement\Media\FileIndex;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Version marks. The address of a file stays after a replacement, so a browser or a CDN
 * could go on showing its old copy. "photo.jpg?ver=1700000000" is a new address for them.
 *
 * The mark is added to the finished page, so it does not matter which editor or builder
 * printed the address; nothing is written into the content.
 */
final class Stamps implements Hookable {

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
		// Before WordPress starts its output buffer for the template (priority 1000).
		add_action( 'wp_before_include_template', array( $this, 'listen' ), 999 );
		// Elementor writes background images into its own CSS files.
		add_filter( 'elementor/files/css/property', array( $this, 'elementor' ) );
	}

	/**
	 * Asks WordPress (6.9+) for the finished page when there is something to mark.
	 */
	public function listen(): void {
		if ( ! FileIndex::has_files() ) {
			return;
		}

		add_filter( 'wp_template_enhancement_output_buffer', array( $this, 'page' ) );

		// Elementor switches the buffer off for every page at priority 1; without it the
		// addresses keep old copies in caches. Plugins that switch it off later (to stream
		// a response, for example) still have the last word.
		if ( did_action( 'elementor/loaded' ) ) {
			add_filter( 'wp_should_output_buffer_template_for_enhancement', '__return_true', 2 );
		}
	}

	/**
	 * Marks a finished page. WordPress passes only HTML here.
	 *
	 * @param string $html Output of the template.
	 */
	public function page( $html ): string {
		$html = (string) $html;

		if ( '' === $html ) {
			return $html;
		}

		try {
			return $this->stamp( $html );
		} catch ( Throwable ) {
			// A page without marks is better than no page.
			return $html;
		}
	}

	/**
	 * Marks the address of an image in the CSS of Elementor.
	 *
	 * @param mixed $value Value of a control.
	 * @return mixed
	 */
	public function elementor( $value ) {
		if ( ! is_array( $value ) || ! is_string( $value['url'] ?? null ) || '' === $value['url'] || ! FileIndex::has_files() ) {
			return $value;
		}

		$url    = empty( $value['id'] ) ? $value['url'] : (string) wp_get_attachment_image_url( (int) $value['id'], empty( $value['size'] ) ? 'full' : $value['size'] );
		$marked = $this->stamp( $url );

		if ( $marked !== $url ) {
			$value['url'] = $marked;
			// With an ID Elementor would look the address up again, without the mark.
			$value['id'] = '';
		}

		return $value;
	}

	/**
	 * Marks all addresses of replaced files in a text.
	 *
	 * @param string $html Text.
	 * @return string
	 */
	public function stamp( $html ) {
		$html    = (string) $html;
		$urls    = new UploadUrls();
		$slash   = '(?:\\\\*/)';
		$chars   = '[^\s"\'<>()?#&,;|\\\\/]+';
		$base    = $slash . implode( '', array_map( static fn( string $part ): string => preg_quote( $part, '~' ) . $slash, array_filter( explode( '/', $urls->path ), static fn( string $part ): bool => '' !== $part ) ) );
		$pattern = '~(' . $base . ')((?:' . $chars . $slash . ')*' . $chars . '\.[A-Za-z0-9]{2,5})(?![\w\-.%])(\?[^\s"\'<>(),\\\\#]*)?~';

		if ( ! preg_match_all( $pattern, $html, $matches ) ) {
			return $html;
		}

		$clean = static fn( string $path ): string => rawurldecode( str_replace( '\\', '', $path ) );
		$rows  = $this->index->lookup( array_map( $clean, array_unique( $matches[2] ) ) );

		if ( ! $rows ) {
			return $html;
		}

		$result = preg_replace_callback(
			$pattern,
			static function ( array $hit ) use ( $rows, $clean, $urls, $html ): string {
				$row = $rows[ $clean( $hit[2][0] ) ] ?? null;

				if ( ! $row || FileIndex::REDIRECT === $row['kind'] || ! $urls->is_own( $html, (int) $hit[1][1] ) ) {
					return $hit[0][0];
				}

				$mark  = 'ver=' . $row['stamp'];
				$query = substr( (string) ( $hit[3][0] ?? '' ), 1 );

				// A mark that got into the content with a copied address is renewed.
				if ( preg_match( '/(?:^|[&;])ver=\d+/', $query ) ) {
					$query = (string) preg_replace( '/(^|[&;])ver=\d+/', '${1}' . $mark, $query, 1 );
				} else {
					$query = $mark . ( '' !== $query ? '&' . $query : '' );
				}

				return $hit[1][0] . $hit[2][0] . '?' . $query;
			},
			$html,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);

		return is_string( $result ) ? $result : $html;
	}
}
