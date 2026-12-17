<?php
/**
 * Checks a new file before it may replace anything.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Security;

use Nakory\MediaReplacement\Settings\Settings;
use Nakory\MediaReplacement\Vendor\SvgSanitize\Sanitizer;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * File validator. The name, the type WordPress reports, the real content and the
 * settings must all agree; anything doubtful is refused.
 */
final class FileValidator {

	/** Extensions that never appear in a name, not even in the middle ("photo.php.jpg"). */
	private const DANGEROUS = '/\.(?:php\d*|phtml|phtm|phps|pht|phar|inc|cgi|pl|py|rb|sh|bash|asp|aspx|ashx|asmx|cer|jsp|jspx|cfm|exe|dll|bat|cmd|msi|scr|vbs|ps1|jar|js|mjs|html?|xhtml|shtml|svgz|htaccess|htpasswd)(?:\.|$)/i';

	/** Code a server could run, wherever it hides in a file. */
	private const CODE = '/<\?php[\s\/]|<\?=\s*(?:\$[a-z_]\w*|`|[a-z_]\w{2,}\s*\()|<\?\s+(?:system|exec|passthru|shell_exec|eval|assert|include|require)\b|<script\s+language\s*=\s*["\']?php|__HALT_COMPILER\s*\(/i';

	/** Actions of a PDF that run something. */
	private const PDF_ACTIVE = '~/(?:JavaScript|Launch)\b~';

	private const CHUNK = 1048576;

	private const OVERLAP = 256;

	/** An image of more pixels takes the server down while its sizes are made. */
	private const MAX_PIXELS = 100000000;

	private const MAX_SVG = 5 * MB_IN_BYTES;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct(
		private readonly Settings $settings,
	) {}

	/**
	 * Checks a file. An SVG is cleaned in place, so the path must be a private copy.
	 *
	 * @param string $path   Absolute path of the file.
	 * @param string $name   Name the user gave it.
	 * @param string $family Family of the file being replaced ("image", "document" …).
	 * @return Candidate|WP_Error
	 */
	public function check( string $path, string $name, string $family ): Candidate|WP_Error {
		clearstatcache( true, $path );

		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return $this->error( 'nkmr_unreadable', __( 'The file could not be read.', 'nakory-media-replacement' ) );
		}

		$size = (int) filesize( $path );
		$max  = $this->settings->max_bytes();

		if ( $size < 1 ) {
			return $this->error( 'nkmr_empty', __( 'The file is empty.', 'nakory-media-replacement' ) );
		}

		if ( $size > $max ) {
			/* translators: %s: size limit, e.g. "20 MB". */
			return $this->error( 'nkmr_too_large', sprintf( __( 'The file is too large. The limit is %s.', 'nakory-media-replacement' ), (string) size_format( $max ) ), 413 );
		}

		$raw  = str_replace( "\0", '', $name );
		$name = sanitize_file_name( wp_basename( $raw ) );

		if ( preg_match( self::DANGEROUS, $raw ) || preg_match( self::DANGEROUS, $name ) || str_starts_with( $name, '.' ) ) {
			return $this->error( 'nkmr_name', __( 'The file name contains a forbidden extension.', 'nakory-media-replacement' ) );
		}

		$type = FileTypes::of( $name );

		// The plugin follows the site: no SVG where WordPress does not let users upload it.
		if ( 'svg' === $type && ! FileTypes::site_allows_svg() ) {
			return $this->error( 'nkmr_svg_site', __( 'This site does not allow SVG files. SVG can be replaced only where the site already allows uploading it, for example with an SVG plugin.', 'nakory-media-replacement' ) );
		}

		if ( '' === $type || ! in_array( $type, $this->settings->types(), true ) ) {
			return $this->error( 'nkmr_type', __( 'Files of this type are not allowed in the plugin settings.', 'nakory-media-replacement' ) );
		}

		if ( FileTypes::family( $type ) !== $family ) {
			return $this->error( 'nkmr_family', __( 'The new file must be of the same kind as the old one: an image replaces an image, a document replaces a document.', 'nakory-media-replacement' ) );
		}

		$mime = $this->mime( $path, $name, $type );

		if ( is_wp_error( $mime ) ) {
			return $mime;
		}

		$width  = 0;
		$height = 0;

		if ( 'svg' === $type ) {
			$clean = $this->clean_svg( $path );

			if ( is_wp_error( $clean ) ) {
				return $clean;
			}

			$size = $clean;
		} elseif ( 'image' === $family ) {
			$image = wp_getimagesize( $path );

			if ( ! is_array( $image ) || $image[0] < 1 || $image[1] < 1 || ( $image['mime'] ?? '' ) !== $mime ) {
				return $this->mismatch();
			}

			list( $width, $height ) = $image;

			/**
			 * Filters how many pixels a new image may have (decompression bombs).
			 *
			 * @param int $pixels Width × height.
			 */
			if ( $width * $height > (int) apply_filters( 'nkmr_max_pixels', self::MAX_PIXELS ) ) {
				return $this->error( 'nkmr_pixels', __( 'The image has too many pixels to be processed safely.', 'nakory-media-replacement' ) );
			}
		}

		$content = $this->scan( $path, $type );

		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$candidate = new Candidate( $path, $name, $type, $mime, $size, (int) $width, (int) $height );

		/**
		 * Filters the result of the checks: return a WP_Error to refuse the file, for
		 * example after a scan with an antivirus program.
		 *
		 * @param true|WP_Error $result    True: the file is accepted.
		 * @param Candidate     $candidate Checked file.
		 */
		$result = apply_filters( 'nkmr_validate_file', true, $candidate );

		if ( true !== $result ) {
			return is_wp_error( $result ) ? $result : $this->error( 'nkmr_refused', __( 'The file did not pass the security check.', 'nakory-media-replacement' ) );
		}

		return $candidate;
	}

	/**
	 * The type according to the name, to WordPress and to the content must be the same.
	 *
	 * @param string $path File.
	 * @param string $name Clean name.
	 * @param string $type Key of the catalogue.
	 * @return string|WP_Error MIME type.
	 */
	private function mime( string $path, string $name, string $type ): string|WP_Error {
		if ( ! extension_loaded( 'fileinfo' ) ) {
			return $this->error( 'nkmr_fileinfo', __( 'The PHP extension "fileinfo" is needed to check files. Ask your hosting provider to switch it on.', 'nakory-media-replacement' ), 500 );
		}

		$finfo = finfo_open( FILEINFO_MIME_TYPE );
		$real  = $finfo ? (string) finfo_file( $finfo, $path ) : '';

		if ( ! in_array( $real, FileTypes::real( $type ), true ) ) {
			return $this->mismatch();
		}

		if ( 'svg' === $type ) {
			// Allowed by the site (checked above), but WordPress cannot check its content:
			// it is parsed and rebuilt instead.
			return FileTypes::mime( $type );
		}

		$known = wp_check_filetype_and_ext( $path, $name, get_allowed_mime_types() );

		if ( empty( $known['ext'] ) || empty( $known['type'] ) ) {
			return $this->error( 'nkmr_wp_type', __( 'WordPress does not allow files of this type on this site, or the content of the file does not match its extension.', 'nakory-media-replacement' ) );
		}

		// WordPress found out that the file is something else than its name says.
		if ( ! empty( $known['proper_filename'] ) && FileTypes::of( (string) $known['proper_filename'] ) !== $type ) {
			return $this->mismatch();
		}

		return (string) $known['type'];
	}

	/**
	 * Looks for code, macros and scripts in the content.
	 *
	 * @param string $path File.
	 * @param string $type Key of the catalogue.
	 * @return true|WP_Error
	 */
	private function scan( string $path, string $type ): true|WP_Error {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Large files are read in pieces; WP_Filesystem only reads them whole.
		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return $this->error( 'nkmr_unreadable', __( 'The file could not be read.', 'nakory-media-replacement' ) );
		}

		$head   = (string) fread( $handle, 8 );
		$tail   = '';
		$active = $this->settings->blocks_active_content();
		$error  = $this->signature( $head, $type ) ? null : $this->mismatch();
		$marks  = array();
		$needed = $this->required_parts( $type );

		rewind( $handle );

		while ( null === $error && ! feof( $handle ) ) {
			$chunk = $tail . (string) fread( $handle, self::CHUNK );
			$tail  = substr( $chunk, -self::OVERLAP );

			if ( preg_match( self::CODE, $chunk ) ) {
				$error = $this->error( 'nkmr_code', __( 'The file contains program code and was refused.', 'nakory-media-replacement' ) );
			} elseif ( in_array( $type, array( 'txt', 'csv' ), true ) && str_contains( $chunk, "\0" ) ) {
				$error = $this->mismatch();
			} elseif ( $active && $this->is_active( $chunk, $type ) ) {
				$error = $this->error( 'nkmr_active', __( 'The document contains scripts or macros and was refused.', 'nakory-media-replacement' ) );
			}

			foreach ( $needed as $part ) {
				if ( str_contains( $chunk, $part ) ) {
					$marks[ $part ] = true;
				}
			}
		}

		fclose( $handle );
		// phpcs:enable

		if ( null === $error && count( $marks ) < count( $needed ) ) {
			$error = $this->mismatch();
		}

		return $error ?? true;
	}

	/**
	 * Whether the first bytes fit the type (for the types finfo is vague about).
	 *
	 * @param string $head First 8 bytes.
	 * @param string $type Key of the catalogue.
	 */
	private function signature( string $head, string $type ): bool {
		return match ( $type ) {
			'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp' => str_starts_with( $head, "PK\x03\x04" ),
			'doc', 'xls', 'ppt' => str_starts_with( $head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" ),
			'pdf'   => str_starts_with( $head, '%PDF-' ),
			'mp3'   => str_starts_with( $head, 'ID3' ) || 1 === preg_match( '/^\xFF[\xE2-\xFF]/', $head ),
			'avif'  => 'ftyp' === substr( $head, 4, 4 ),
			default => true,
		};
	}

	/**
	 * Names of archive members a document of this type always has.
	 *
	 * @param string $type Key of the catalogue.
	 * @return string[]
	 */
	private function required_parts( string $type ): array {
		return match ( $type ) {
			'docx'  => array( '[Content_Types].xml', 'word/' ),
			'xlsx'  => array( '[Content_Types].xml', 'xl/' ),
			'pptx'  => array( '[Content_Types].xml', 'ppt/' ),
			'odt', 'ods', 'odp' => array( FileTypes::mime( $type ), 'content.xml' ),
			default => array(),
		};
	}

	/**
	 * Whether a piece of a document holds scripts or macros.
	 *
	 * @param string $chunk Piece of the file.
	 * @param string $type  Key of the catalogue.
	 */
	private function is_active( string $chunk, string $type ): bool {
		switch ( $type ) {
			case 'pdf':
				// Letters of a name may be written as #xx.
				$plain = (string) preg_replace_callback( '/#([0-9a-f]{2})/i', static fn( array $m ): string => chr( (int) hexdec( $m[1] ) ), $chunk );

				return 1 === preg_match( self::PDF_ACTIVE, $plain );

			case 'docx':
			case 'xlsx':
			case 'pptx':
				return false !== stripos( $chunk, 'vbaProject.bin' );

			case 'odt':
			case 'ods':
			case 'odp':
				return str_contains( $chunk, 'Basic/script-lc.xml' ) || str_contains( $chunk, 'Scripts/python/' );

			case 'doc':
			case 'xls':
			case 'ppt':
				return str_contains( $chunk, "_\0V\0B\0A\0_\0P\0R\0O\0J\0E\0C\0T\0" );

			case 'rtf':
				return 1 === preg_match( '/\\\\obj(?:data|autlink|update|emb)\b/i', $chunk );
		}

		return false;
	}

	/**
	 * Rebuilds an SVG from allowed elements and attributes only.
	 *
	 * @param string $path File (changed in place).
	 * @return int|WP_Error New size.
	 */
	private function clean_svg( string $path ): int|WP_Error {
		if ( filesize( $path ) > self::MAX_SVG ) {
			return $this->error( 'nkmr_svg_size', __( 'The SVG file is too large to be checked.', 'nakory-media-replacement' ), 413 );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions -- Local private copy of the upload.
		$dirty = (string) file_get_contents( $path );

		if ( false === stripos( $dirty, '<svg' ) ) {
			return $this->mismatch();
		}

		$sanitizer = new Sanitizer();
		$sanitizer->removeRemoteReferences( true );
		$clean = $sanitizer->sanitize( $dirty );

		if ( ! is_string( $clean ) || false === stripos( $clean, '<svg' ) ) {
			return $this->error( 'nkmr_svg', __( 'The SVG file could not be cleaned safely and was refused.', 'nakory-media-replacement' ) );
		}

		if ( strlen( $clean ) !== file_put_contents( $path, $clean, LOCK_EX ) ) {
			return $this->error( 'nkmr_write', __( 'The file could not be saved on the server.', 'nakory-media-replacement' ), 500 );
		}
		// phpcs:enable

		return strlen( $clean );
	}

	/**
	 * The content is not what the name promises.
	 */
	private function mismatch(): WP_Error {
		return $this->error( 'nkmr_mismatch', __( 'The content of the file does not match its extension.', 'nakory-media-replacement' ) );
	}

	/**
	 * Error with an HTTP status.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private function error( string $code, string $message, int $status = 422 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
