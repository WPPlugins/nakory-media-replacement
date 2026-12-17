<?php
/**
 * Chooses the names of the files after a replacement.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Replace;

use Nakory\MediaReplacement\Media\FileEntry;
use Nakory\MediaReplacement\Media\FileIndex;
use Nakory\MediaReplacement\Media\Library;
use Nakory\MediaReplacement\Security\FileTypes;
use Nakory\MediaReplacement\Storage\Version;

defined( 'ABSPATH' ) || exit;

/**
 * Names. Every old name gets exactly one new name in the same folder, so links can be
 * updated one by one and brought back the same way.
 */
final class Names {

	/**
	 * Constructor.
	 *
	 * @param FileIndex $index Names the plugin looks after.
	 */
	public function __construct(
		private readonly FileIndex $index,
	) {}

	/**
	 * Path of the file WordPress makes the sizes from: the full original of a scaled
	 * image, otherwise the attached file.
	 *
	 * @param Version $version Files of the attachment.
	 */
	public function base( Version $version ): string {
		$main = $this->main( $version );
		$meta = $version->snapshot['meta']['_wp_attachment_metadata'] ?? null;
		$full = is_array( $meta ) && is_string( $meta['original_image'] ?? null ) ? $this->folder( $main ) . wp_basename( $meta['original_image'] ) : '';

		return '' !== $full && FileTypes::of( $full ) === FileTypes::of( $main ) ? $full : $main;
	}

	/**
	 * Path of the attached file of a version.
	 *
	 * @param Version $version Version.
	 */
	public function main( Version $version ): string {
		foreach ( $version->files as $file ) {
			if ( FileEntry::MAIN === $file['role'] ) {
				return $file['path'];
			}
		}

		return '';
	}

	/**
	 * Names that stay as they are.
	 *
	 * @param Version $version Files before the replacement.
	 * @return array<string, string> Old path => new path.
	 */
	public function same( Version $version ): array {
		$paths = array_column( $this->linkable( $version ), 'path' );

		return array_combine( $paths, $paths );
	}

	/**
	 * Names with a new extension. A number is added when a name is taken by another file.
	 *
	 * @param Version $version Files before the replacement.
	 * @param string  $type    New type (key of FileTypes).
	 * @param int[]   $ids     Attachments that share the file.
	 * @return array{base: string, map: array<string, string>}
	 */
	public function with_type( Version $version, string $type, array $ids ): array {
		$base   = $this->base( $version );
		$stem   = pathinfo( $base, PATHINFO_FILENAME );
		$folder = $this->folder( $base );
		$own    = array_column( $version->files, 'path' );

		for ( $number = 0; ; $number++ ) {
			$suffix = $number > 0 ? '-' . $number : '';
			$map    = $this->rename( $version, $stem . $suffix, $suffix, $type );
			$target = $folder . $stem . $suffix . '.' . $type;

			if ( ! $this->is_taken( array_merge( array( $target ), array_values( $map ) ), $own, $ids ) && ! $this->has_sizes( $target, $own ) ) {
				return array(
					'base' => $target,
					'map'  => $map,
				);
			}
		}
	}

	/**
	 * Names that fit a version that is brought back.
	 *
	 * @param Version $now   Files before the rollback.
	 * @param Version $then  Files to bring back.
	 * @param int[]   $ids   Attachments that share the file.
	 * @return array<string, string>|null Null when a name of the old version now belongs to another file.
	 */
	public function back_to( Version $now, Version $then, array $ids ): ?array {
		$own   = array_column( $now->files, 'path' );
		$paths = array_column( $then->files, 'path' );

		if ( $this->is_taken( $paths, $own, $ids ) ) {
			return null;
		}

		$map  = $this->rename( $now, pathinfo( $this->base( $then ), PATHINFO_FILENAME ), '', strtolower( pathinfo( $this->main( $then ), PATHINFO_EXTENSION ) ) );
		$main = $this->main( $then );

		foreach ( $map as $old => $new ) {
			if ( in_array( $old, $paths, true ) ) {
				$map[ $old ] = $old;
			} elseif ( ! in_array( $new, $paths, true ) && $this->is_taken( array( $new ), $own, $ids ) ) {
				$map[ $old ] = $main;
			}
		}

		return $map;
	}

	/**
	 * Files links can point to: all but the by-products of optimisation plugins.
	 *
	 * @param Version $version Version.
	 * @return array<int, array{path: string, key: string, role: string, stored: string, size: int, hash: string}>
	 */
	public function linkable( Version $version ): array {
		return array_values( array_filter( $version->files, static fn( array $file ): bool => FileEntry::EXTRA !== $file['role'] ) );
	}

	/**
	 * Swaps the beginning and the extension of all names.
	 *
	 * @param Version $version   Files.
	 * @param string  $stem      New beginning: "photo" of "photo-300x200.jpg".
	 * @param string  $suffix    Added to names with another beginning.
	 * @param string  $extension New extension of files that have the type of the main file.
	 * @return array<string, string>
	 */
	private function rename( Version $version, string $stem, string $suffix, string $extension ): array {
		$old_stem = pathinfo( $this->base( $version ), PATHINFO_FILENAME );
		$type     = FileTypes::of( $this->main( $version ) );
		$map      = array();

		foreach ( $this->linkable( $version ) as $file ) {
			$name = pathinfo( $file['path'], PATHINFO_FILENAME );
			$ext  = pathinfo( $file['path'], PATHINFO_EXTENSION );
			$name = str_starts_with( $name, $old_stem ) ? $stem . substr( $name, strlen( $old_stem ) ) : $name . $suffix;

			$map[ $file['path'] ] = $this->folder( $file['path'] ) . $name . '.' . ( FileTypes::of( $file['path'] ) === $type ? $extension : $ext );
		}

		return $map;
	}

	/**
	 * Whether a path belongs to another file, now or in the history of another attachment.
	 *
	 * @param string[] $paths Paths.
	 * @param string[] $own   Paths of this attachment.
	 * @param int[]    $ids   Attachments that share the file.
	 */
	private function is_taken( array $paths, array $own, array $ids ): bool {
		$paths = array_diff( $paths, $own );

		foreach ( $paths as $path ) {
			$file = Library::absolute( $path );

			if ( '' === $file || file_exists( $file ) ) {
				return true;
			}
		}

		return array() !== array_filter( $this->index->find( $paths ), static fn( array $row ): bool => ! in_array( $row['attachment_id'], $ids, true ) );
	}

	/**
	 * Whether the folder has image sizes of another file under the same name.
	 *
	 * @param string   $target Path of the new file.
	 * @param string[] $own    Paths of this attachment.
	 */
	private function has_sizes( string $target, array $own ): bool {
		$dir     = dirname( Library::absolute( $target ) );
		$pattern = '~^' . preg_quote( pathinfo( $target, PATHINFO_FILENAME ), '~' ) . '-(?:\d+x\d+|scaled|rotated)\.' . preg_quote( pathinfo( $target, PATHINFO_EXTENSION ), '~' ) . '$~i';
		$folder  = $this->folder( $target );

		foreach ( (array) scandir( $dir ) as $name ) {
			if ( preg_match( $pattern, (string) $name ) && ! in_array( $folder . $name, $own, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Folder of a path, with a slash at the end; empty for the uploads folder itself.
	 *
	 * @param string $path Path.
	 */
	private function folder( string $path ): string {
		$folder = dirname( $path );

		return '.' === $folder ? '' : $folder . '/';
	}
}
