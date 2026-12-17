<?php
/**
 * A new file that passed the checks.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Checked file: where it is and what it really is.
 */
final readonly class Candidate {

	/**
	 * Constructor.
	 *
	 * @param string $path   Absolute path of the checked file.
	 * @param string $name   Clean file name.
	 * @param string $type   Key of the catalogue (FileTypes).
	 * @param string $mime   MIME type WordPress uses for it.
	 * @param int    $size   Size in bytes.
	 * @param int    $width  Width in pixels (0: not an image).
	 * @param int    $height Height in pixels.
	 */
	public function __construct(
		public string $path,
		public string $name,
		public string $type,
		public string $mime,
		public int $size,
		public int $width,
		public int $height,
	) {}
}
