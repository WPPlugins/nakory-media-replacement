<?php
/**
 * Changes texts inside serialized PHP data without unserializing it.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Links;

use UnexpectedValueException;

defined( 'ABSPATH' ) || exit;

/**
 * Serialized text. unserialize() would create objects of other plugins and run their
 * code (or lose them when their class is not loaded). This class reads the format
 * itself: only the texts change, with their length; everything else stays as it is.
 */
final class SerializedText {

	private const MAX_DEPTH = 200;

	/** Reading position. */
	private int $at = 0;

	/**
	 * Constructor.
	 *
	 * @param string                   $data Serialized data.
	 * @param callable(string): string $map  Changes a text.
	 */
	private function __construct(
		private readonly string $data,
		private $map,
	) {}

	/**
	 * Applies a function to all texts of serialized data (not to array keys).
	 *
	 * @param string                   $data Serialized data.
	 * @param callable(string): string $map  Changes a text.
	 * @return string|null Null when the data is damaged or of an unknown format.
	 */
	public static function map( string $data, callable $map ): ?string {
		$trimmed = trim( $data );
		$reader  = new self( $trimmed, $map );

		try {
			$result = $reader->value( 0 );
		} catch ( UnexpectedValueException ) {
			return null;
		}

		if ( strlen( $trimmed ) !== $reader->at ) {
			return null;
		}

		// White space around the value stays as it was.
		$start = strlen( $data ) - strlen( ltrim( $data ) );

		return substr( $data, 0, $start ) . $result . substr( $data, $start + strlen( $trimmed ) );
	}

	/**
	 * Reads one value and returns it, changed.
	 *
	 * @param int $depth Nesting.
	 * @throws UnexpectedValueException When the data is damaged.
	 */
	private function value( int $depth ): string {
		if ( $depth > self::MAX_DEPTH ) {
			throw new UnexpectedValueException( 'depth' );
		}

		switch ( $this->data[ $this->at ] ?? '' ) {
			case 's':
				$text = $this->text();
				$text = ( $this->map )( $text );

				return 's:' . strlen( $text ) . ':"' . $text . '";';

			case 'a':
				$head = $this->take( '/\Ga:(\d+):\{/' );

				return $head[0] . $this->pairs( (int) $head[1], $depth ) . '}';

			case 'O':
				$head = $this->take( '/\GO:\d+:"[^"]+":(\d+):\{/' );

				return $head[0] . $this->pairs( (int) $head[1], $depth ) . '}';

			case 'C':
				// Format of the class itself: copied as it is.
				$head = $this->take( '/\GC:\d+:"[^"]+":(\d+):\{/' );
				$body = substr( $this->data, $this->at, (int) $head[1] );

				$this->at += (int) $head[1];
				$this->expect( '}' );

				return $head[0] . $body . '}';

			default:
				return $this->take( '/\G(?:N|b:[01]|i:[+-]?\d+|d:[^;]{1,40}|[rR]:\d+|E:\d+:"[^"]+");/' )[0];
		}
	}

	/**
	 * Reads keys and values up to the closing brace.
	 *
	 * @param int $count Number of pairs.
	 * @param int $depth Nesting.
	 */
	private function pairs( int $count, int $depth ): string {
		$out = '';

		for ( $i = 0; $i < $count; $i++ ) {
			if ( 's' === ( $this->data[ $this->at ] ?? '' ) ) {
				$key  = $this->text();
				$out .= 's:' . strlen( $key ) . ':"' . $key . '";';
			} else {
				$out .= $this->take( '/\Gi:-?\d+;/' )[0];
			}

			$out .= $this->value( $depth + 1 );
		}

		$this->expect( '}' );

		return $out;
	}

	/**
	 * Reads a text.
	 */
	private function text(): string {
		$length = (int) $this->take( '/\Gs:(\d+):"/' )[1];
		$text   = substr( $this->data, $this->at, $length );

		$this->at += $length;
		$this->expect( '";' );

		return $text;
	}

	/**
	 * Reads what an expression matches at the current position.
	 *
	 * @param string $pattern Expression that starts with \G.
	 * @return string[]
	 * @throws UnexpectedValueException When it does not match.
	 */
	private function take( string $pattern ): array {
		if ( ! preg_match( $pattern, $this->data, $match, 0, $this->at ) ) {
			throw new UnexpectedValueException( 'format' );
		}

		$this->at += strlen( $match[0] );

		return $match;
	}

	/**
	 * Reads a fixed text.
	 *
	 * @param string $text Text that must follow.
	 * @throws UnexpectedValueException When something else follows.
	 */
	private function expect( string $text ): void {
		if ( substr( $this->data, $this->at, strlen( $text ) ) !== $text ) {
			throw new UnexpectedValueException( 'format' );
		}

		$this->at += strlen( $text );
	}
}
