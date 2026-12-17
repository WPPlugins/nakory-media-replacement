<?php
/**
 * Changes file names in links, in any kind of stored text.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Links;

defined( 'ABSPATH' ) || exit;

/**
 * Rewriter. Only the file name at the end of an address changes, in the spelling the
 * address is written in, so JSON, shortcodes and block attributes stay valid.
 */
final class Rewriter {

	/**
	 * File name in some spelling => new name in the same spelling.
	 *
	 * @var array<string, string>
	 */
	private array $names = array();

	/** Expression for all addresses; empty when there is nothing to change. */
	private string $pattern = '';

	/** Whether the last value could not be read safely (damaged serialized data). */
	public bool $skipped = false;

	/** Number of links found in the last value. */
	public int $found = 0;

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $map  Old path => new path, relative to the uploads folder. A file never moves to another folder.
	 * @param UploadUrls            $urls Addresses of the uploads folder.
	 */
	public function __construct(
		private readonly array $map,
		private readonly UploadUrls $urls,
	) {
		$folders = array();

		foreach ( $map as $old => $new ) {
			$olds = UploadUrls::spellings( wp_basename( $old ) );
			$news = UploadUrls::spellings( wp_basename( $new ) );

			foreach ( $olds as $index => $spelling ) {
				$this->names[ $spelling ] ??= $news[ $index ];
			}

			$folders[ dirname( $old ) ] = true;
		}

		if ( ! $map ) {
			return;
		}

		$folder = (string) array_key_first( $folders );
		$parts  = '.' === $folder ? array() : explode( '/', $folder );
		$names  = array_map( 'strval', array_keys( $this->names ) );

		usort( $names, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		$this->pattern = '~((?i:' . $urls->pattern() . ')'
			. implode( '', array_map( static fn( string $part ): string => UploadUrls::any( $part ) . '(?i:' . UploadUrls::SLASH . ')', $parts ) )
			. ')(' . implode( '|', array_map( static fn( string $name ): string => preg_quote( $name, '~' ), $names ) ) . ')(?![\w\-]|\.\w)~';
	}

	/**
	 * Texts a database row must contain to be worth reading.
	 *
	 * @return string[]
	 */
	public function needles(): array {
		$stems = array();

		foreach ( array_keys( $this->map ) as $path ) {
			$stems[] = (string) preg_replace( '/-\d+x\d+$/', '', pathinfo( wp_basename( $path ), PATHINFO_FILENAME ) );
		}

		$stems = array_unique( $stems );
		// "photo" also finds "photo-scaled".
		$stems = array_filter( $stems, static fn( string $stem ): bool => ! array_filter( $stems, static fn( string $other ): bool => $other !== $stem && str_starts_with( $stem, $other ) ) );
		$all   = array();

		foreach ( $stems as $stem ) {
			$all = array_merge( $all, UploadUrls::spellings( $stem ) );
		}

		return array_values( array_unique( $all ) );
	}

	/**
	 * Changes the links of a stored value.
	 *
	 * @param string $value Text, HTML, JSON or serialized data.
	 * @return string New value; the same one when nothing was found.
	 */
	public function rewrite( string $value ): string {
		$this->skipped = false;
		$this->found   = 0;

		return '' === $this->pattern ? $value : $this->value( $value, 0 );
	}

	/**
	 * Changes a value, also when it is serialized data inside serialized data.
	 *
	 * @param string $value Value.
	 * @param int    $depth Nesting.
	 */
	private function value( string $value, int $depth ): string {
		if ( $depth < 5 && is_serialized( $value ) ) {
			$found  = $this->found;
			$result = SerializedText::map( $value, fn( string $text ): string => $this->value( $text, $depth + 1 ) );

			if ( null === $result ) {
				// Changing a text without its length would destroy the data.
				$this->found   = $found;
				$this->skipped = $this->skipped || 1 === preg_match( $this->pattern, $value );

				return $value;
			}

			return $this->found > $found ? $result : $value;
		}

		return $this->text( $value );
	}

	/**
	 * Changes a plain text.
	 *
	 * @param string $text Text.
	 */
	private function text( string $text ): string {
		// WPBakery keeps "raw HTML" and "raw JS" as base64 of percent-encoded text.
		if ( str_contains( $text, '[vc_raw_' ) ) {
			$decoded_text = preg_replace_callback(
				'~(\[vc_raw_(?:html|js)\b[^\]]*\])([A-Za-z0-9+/=\s]+)(\[/vc_raw_)~',
				function ( array $m ): string {
					// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions -- Format of WPBakery.
					$decoded = base64_decode( trim( $m[2] ), true );

					if ( ! is_string( $decoded ) ) {
						return $m[0];
					}

					$html    = rawurldecode( $decoded );
					$changed = $this->text( $html );

					return $changed === $html ? $m[0] : $m[1] . base64_encode( rawurlencode( $changed ) ) . $m[3];
					// phpcs:enable
				},
				$text
			);

			// Null after an engine error.
			$text = $decoded_text ?? $text;
		}

		$result = preg_replace_callback(
			$this->pattern,
			function ( array $hit ) use ( $text ): string {
				// PREG_OFFSET_CAPTURE: every group is a pair of text and offset.
				$folder = (string) $hit[1][0];
				$offset = (int) $hit[1][1];
				$name   = (string) $hit[2][0];

				if ( ! $this->urls->is_own( $text, $offset ) ) {
					return $folder . $name;
				}

				++$this->found;

				return $folder . ( $this->names[ $name ] ?? $name );
			},
			$text,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);

		return is_string( $result ) ? $result : $text;
	}
}
