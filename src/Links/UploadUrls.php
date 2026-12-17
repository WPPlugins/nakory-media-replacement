<?php
/**
 * Recognises addresses of the uploads folder in any text.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Links;

defined( 'ABSPATH' ) || exit;

/**
 * Upload URLs. Builders store the same address in many spellings: with slashes, with
 * slashes escaped for JSON ("\/"), or percent-encoded ("%2F"). Addresses of other sites
 * that happen to have the same path are told apart by their host.
 */
final class UploadUrls {

	/** One slash of an address, in any spelling. */
	public const SLASH = '(?:(?:\\\\|%5C)*(?:/|%2F))';

	/**
	 * Host names of this site.
	 *
	 * @var string[]
	 */
	private readonly array $hosts;

	/** Path of the uploads folder, like "wp-content/uploads". */
	public readonly string $path;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$base  = (string) wp_get_upload_dir()['baseurl'];
		$hosts = array();

		foreach ( array( $base, home_url(), site_url() ) as $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

			if ( '' !== $host ) {
				$bare    = (string) preg_replace( '/^www\./', '', $host );
				$hosts[] = $bare;
				$hosts[] = 'www.' . $bare;
			}
		}

		/**
		 * Filters the host names whose addresses belong to this site. Add the host of a
		 * CDN when it is written into the content.
		 *
		 * @param string[] $hosts Host names, lowercase.
		 */
		$this->hosts = array_map( 'strval', (array) apply_filters( 'nkmr_link_hosts', array_values( array_unique( $hosts ) ) ) );
		$this->path  = trim( (string) wp_parse_url( $base, PHP_URL_PATH ), '/' );
	}

	/**
	 * Expression for the path of the uploads folder, with the slash before it and after it.
	 */
	public function pattern(): string {
		$parts = array_filter( explode( '/', $this->path ), static fn( string $part ): bool => '' !== $part );

		return self::SLASH . implode( '', array_map( static fn( string $part ): string => self::any( $part ) . self::SLASH, $parts ) );
	}

	/**
	 * Expression for a piece of a path in all its spellings.
	 *
	 * @param string $part Folder or file name.
	 */
	public static function any( string $part ): string {
		return '(?:' . implode( '|', array_map( static fn( string $text ): string => preg_quote( $text, '~' ), array_unique( self::spellings( $part ) ) ) ) . ')';
	}

	/**
	 * Spellings of a piece of a path. The order is fixed: the same position of two lists
	 * is the same spelling. Plain Latin names have one spelling only.
	 *
	 * @param string $part Folder or file name.
	 * @return string[]
	 */
	public static function spellings( string $part ): array {
		$encoded = rawurlencode( $part );
		$json    = json_encode( $part ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The plain escaping is wanted.
		$json    = is_string( $json ) ? substr( $json, 1, -1 ) : $part;

		return array(
			$part,
			$encoded,
			(string) preg_replace_callback( '/%[0-9A-F]{2}/', static fn( array $m ): string => strtolower( $m[0] ), $encoded ),
			str_replace( '%', '%25', $encoded ),
			$json,
			str_replace( '\\', '\\\\', $json ),
			str_replace( '\\', '%5C', $json ),
		);
	}

	/**
	 * Whether the address found at an offset belongs to this site.
	 *
	 * @param string $text   Text.
	 * @param int    $offset Where the path of the uploads folder starts (its first slash).
	 */
	public function is_own( string $text, int $offset ): bool {
		$before = substr( $text, max( 0, $offset - 300 ), min( 300, $offset ) );

		if ( preg_match( '~' . self::SLASH . '{2}([^\s"\'<>()\[\]{},;|\\\\/%?#&=:]+)(?:(?::|%3A)\d+)?$~i', $before, $match ) ) {
			return in_array( strtolower( $match[1] ), $this->hosts, true );
		}

		// No host: a path from the root of the site ("/wp-content/uploads/…") or from the
		// page ("../wp-content/uploads/…"). It must be the beginning of an address.
		return '' !== $this->path
			&& 1 === preg_match( '~(?:^|[\s"\'(=,;>|:\[]|\\\\|%2[0278C]|%3[AD]|%5B|u0022|u0027|(?:^|[\s"\'(=/])\.{1,2})$~i', $before );
	}
}
