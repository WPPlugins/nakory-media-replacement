<?php
/**
 * A saved version of an attachment.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Files of an attachment at some moment and everything WordPress stored about them.
 */
final readonly class Version {

	/**
	 * Constructor.
	 *
	 * @param int                                                                                                 $id            Version ID.
	 * @param int                                                                                                 $attachment_id Attachment ID.
	 * @param string                                                                                              $folder        Folder in the vault.
	 * @param string                                                                                              $file_name     Name of the main file.
	 * @param string                                                                                              $mime          MIME type.
	 * @param int                                                                                                 $size          Size of the main file.
	 * @param int                                                                                                 $width         Width in pixels.
	 * @param int                                                                                                 $height        Height in pixels.
	 * @param array<int, array{path: string, key: string, role: string, stored: string, size: int, hash: string}> $files         Files.
	 * @param array<string, mixed>                                                                                $snapshot      Data of the attachment (Library::snapshot()).
	 * @param string                                                                                              $created_at    Date, UTC.
	 */
	public function __construct(
		public int $id,
		public int $attachment_id,
		public string $folder,
		public string $file_name,
		public string $mime,
		public int $size,
		public int $width,
		public int $height,
		public array $files,
		public array $snapshot,
		public string $created_at,
	) {}
}
