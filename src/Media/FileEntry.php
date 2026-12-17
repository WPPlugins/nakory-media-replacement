<?php
/**
 * One file of an attachment.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Media;

defined( 'ABSPATH' ) || exit;

/**
 * A file on the disk that belongs to an attachment.
 */
final readonly class FileEntry {

	/** The attached file itself. */
	public const MAIN = 'main';

	/** Image sizes, the full original, the images kept by the WordPress editor. */
	public const PART = 'part';

	/** Copy under an old name, made by this plugin so old links keep working. */
	public const ALIAS = 'alias';

	/** "photo.jpg.webp" next to "photo.jpg", made by an optimisation plugin. */
	public const EXTRA = 'extra';

	/**
	 * Constructor.
	 *
	 * @param string $path Path relative to the uploads folder.
	 * @param string $key  Size the file stands for: "full" or the name of an image size.
	 * @param string $role One of the constants above.
	 */
	public function __construct(
		public string $path,
		public string $key,
		public string $role,
	) {}
}
