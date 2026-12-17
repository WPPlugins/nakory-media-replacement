<?php
/**
 * Catalogue of the file types the plugin can work with.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Security;

defined( 'ABSPATH' ) || exit;

/**
 * File types. Only types of this list can be allowed in the settings: scripts, HTML,
 * macro-enabled documents and executables are not here and cannot be switched on.
 */
final class FileTypes {

	/**
	 * Extension => family, MIME type, what the content check may report for it, and
	 * whether the type is allowed by default.
	 *
	 * @var array<string, array{family: string, mime: string, real: string[], default: bool}>
	 */
	private const TYPES = array(
		'jpg'  => array(
			'family'  => 'image',
			'mime'    => 'image/jpeg',
			'real'    => array( 'image/jpeg' ),
			'default' => true,
		),
		'png'  => array(
			'family'  => 'image',
			'mime'    => 'image/png',
			'real'    => array( 'image/png' ),
			'default' => true,
		),
		'gif'  => array(
			'family'  => 'image',
			'mime'    => 'image/gif',
			'real'    => array( 'image/gif' ),
			'default' => true,
		),
		'webp' => array(
			'family'  => 'image',
			'mime'    => 'image/webp',
			'real'    => array( 'image/webp' ),
			'default' => true,
		),
		'avif' => array(
			'family'  => 'image',
			'mime'    => 'image/avif',
			'real'    => array( 'image/avif', 'application/octet-stream' ),
			'default' => true,
		),
		'svg'  => array(
			'family'  => 'image',
			'mime'    => 'image/svg+xml',
			'real'    => array( 'image/svg+xml', 'image/svg', 'text/xml', 'application/xml', 'text/plain', 'text/html' ),
			'default' => true,
		),
		'pdf'  => array(
			'family'  => 'document',
			'mime'    => 'application/pdf',
			'real'    => array( 'application/pdf' ),
			'default' => true,
		),
		'docx' => array(
			'family'  => 'document',
			'mime'    => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'real'    => self::ZIP,
			'default' => true,
		),
		'xlsx' => array(
			'family'  => 'document',
			'mime'    => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'real'    => self::ZIP,
			'default' => true,
		),
		'pptx' => array(
			'family'  => 'document',
			'mime'    => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			'real'    => self::ZIP,
			'default' => true,
		),
		'odt'  => array(
			'family'  => 'document',
			'mime'    => 'application/vnd.oasis.opendocument.text',
			'real'    => self::ZIP,
			'default' => true,
		),
		'ods'  => array(
			'family'  => 'document',
			'mime'    => 'application/vnd.oasis.opendocument.spreadsheet',
			'real'    => self::ZIP,
			'default' => true,
		),
		'odp'  => array(
			'family'  => 'document',
			'mime'    => 'application/vnd.oasis.opendocument.presentation',
			'real'    => self::ZIP,
			'default' => true,
		),
		'doc'  => array(
			'family'  => 'document',
			'mime'    => 'application/msword',
			'real'    => self::OLE,
			'default' => false,
		),
		'xls'  => array(
			'family'  => 'document',
			'mime'    => 'application/vnd.ms-excel',
			'real'    => self::OLE,
			'default' => false,
		),
		'ppt'  => array(
			'family'  => 'document',
			'mime'    => 'application/vnd.ms-powerpoint',
			'real'    => self::OLE,
			'default' => false,
		),
		'rtf'  => array(
			'family'  => 'document',
			'mime'    => 'application/rtf',
			'real'    => array( 'text/rtf', 'application/rtf' ),
			'default' => false,
		),
		'txt'  => array(
			'family'  => 'document',
			'mime'    => 'text/plain',
			'real'    => array( 'text/plain' ),
			'default' => true,
		),
		'csv'  => array(
			'family'  => 'document',
			'mime'    => 'text/csv',
			'real'    => array( 'text/csv', 'text/plain', 'application/csv' ),
			'default' => true,
		),
		'mp3'  => array(
			'family'  => 'audio',
			'mime'    => 'audio/mpeg',
			'real'    => array( 'audio/mpeg', 'application/octet-stream' ),
			'default' => true,
		),
		'm4a'  => array(
			'family'  => 'audio',
			'mime'    => 'audio/mpeg',
			'real'    => array( 'audio/mp4', 'audio/x-m4a', 'video/mp4' ),
			'default' => true,
		),
		'ogg'  => array(
			'family'  => 'audio',
			'mime'    => 'audio/ogg',
			'real'    => array( 'audio/ogg', 'application/ogg' ),
			'default' => true,
		),
		'wav'  => array(
			'family'  => 'audio',
			'mime'    => 'audio/wav',
			'real'    => array( 'audio/wav', 'audio/x-wav', 'audio/vnd.wave' ),
			'default' => true,
		),
		'flac' => array(
			'family'  => 'audio',
			'mime'    => 'audio/flac',
			'real'    => array( 'audio/flac', 'audio/x-flac' ),
			'default' => false,
		),
		'mp4'  => array(
			'family'  => 'video',
			'mime'    => 'video/mp4',
			'real'    => array( 'video/mp4', 'video/x-m4v', 'video/quicktime' ),
			'default' => true,
		),
		'mov'  => array(
			'family'  => 'video',
			'mime'    => 'video/quicktime',
			'real'    => array( 'video/quicktime', 'video/mp4' ),
			'default' => true,
		),
		'webm' => array(
			'family'  => 'video',
			'mime'    => 'video/webm',
			'real'    => array( 'video/webm', 'video/x-matroska' ),
			'default' => true,
		),
		'ogv'  => array(
			'family'  => 'video',
			'mime'    => 'video/ogg',
			'real'    => array( 'video/ogg', 'application/ogg' ),
			'default' => false,
		),
		'zip'  => array(
			'family'  => 'archive',
			'mime'    => 'application/zip',
			'real'    => array( 'application/zip' ),
			'default' => false,
		),
		'rar'  => array(
			'family'  => 'archive',
			'mime'    => 'application/rar',
			'real'    => array( 'application/x-rar', 'application/x-rar-compressed', 'application/vnd.rar', 'application/rar' ),
			'default' => false,
		),
		'7z'   => array(
			'family'  => 'archive',
			'mime'    => 'application/x-7z-compressed',
			'real'    => array( 'application/x-7z-compressed' ),
			'default' => false,
		),
	);

	private const ZIP = array(
		'application/zip',
		'application/octet-stream',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'application/vnd.oasis.opendocument.text',
		'application/vnd.oasis.opendocument.spreadsheet',
		'application/vnd.oasis.opendocument.presentation',
	);

	private const OLE = array(
		'application/msword',
		'application/vnd.ms-excel',
		'application/vnd.ms-powerpoint',
		'application/vnd.ms-office',
		'application/CDFV2',
		'application/x-ole-storage',
	);

	/** Other spellings of an extension. */
	private const SYNONYMS = array(
		'jpeg' => 'jpg',
		'jpe'  => 'jpg',
		'm4v'  => 'mp4',
		'oga'  => 'ogg',
	);

	/**
	 * Key of the catalogue for a file extension.
	 *
	 * @param string $extension Extension, without the dot.
	 * @return string Empty when the type is unknown.
	 */
	public static function key( string $extension ): string {
		$extension = strtolower( $extension );
		$extension = self::SYNONYMS[ $extension ] ?? $extension;

		return isset( self::TYPES[ $extension ] ) ? $extension : '';
	}

	/**
	 * Key of the catalogue for a file name.
	 *
	 * @param string $name File name or path.
	 * @return string Empty when the type is unknown.
	 */
	public static function of( string $name ): string {
		return self::key( pathinfo( $name, PATHINFO_EXTENSION ) );
	}

	/**
	 * Family of a type: only files of one family replace each other, because an image
	 * block cannot show a document.
	 *
	 * @param string $key Catalogue key.
	 * @return string "image", "document", "audio", "video", "archive" or an empty string.
	 */
	public static function family( string $key ): string {
		return self::TYPES[ $key ]['family'] ?? '';
	}

	/**
	 * MIME type.
	 *
	 * @param string $key Catalogue key.
	 */
	public static function mime( string $key ): string {
		return self::TYPES[ $key ]['mime'] ?? '';
	}

	/**
	 * MIME types the content check may report for a type.
	 *
	 * @param string $key Catalogue key.
	 * @return string[]
	 */
	public static function real( string $key ): array {
		return self::TYPES[ $key ]['real'] ?? array();
	}

	/**
	 * Types allowed until the administrator chooses others.
	 *
	 * @return string[]
	 */
	public static function defaults(): array {
		return array_keys( array_filter( self::TYPES, static fn( array $type ): bool => $type['default'] ) );
	}

	/**
	 * Types by family, for the settings.
	 *
	 * @return array<string, string[]>
	 */
	public static function by_family(): array {
		$families = array();

		foreach ( self::TYPES as $key => $type ) {
			$families[ $type['family'] ][] = (string) $key;
		}

		return $families;
	}

	/**
	 * Whether WordPress lets the current user upload SVG files on this site. WordPress
	 * itself never does; an SVG plugin, the theme or the site's own code may allow it.
	 * The plugin never allows SVG by itself.
	 */
	public static function site_allows_svg(): bool {
		return 'svg' === wp_check_filetype( 'file.svg', get_allowed_mime_types() )['ext'];
	}

	/**
	 * Every known key.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		return array_map( 'strval', array_keys( self::TYPES ) );
	}

	/**
	 * File extensions of a key, as a file picker needs them.
	 *
	 * @param string $key Catalogue key.
	 * @return string[]
	 */
	public static function extensions( string $key ): array {
		return array_merge( array( $key ), array_map( 'strval', array_keys( self::SYNONYMS, $key, true ) ) );
	}
}
