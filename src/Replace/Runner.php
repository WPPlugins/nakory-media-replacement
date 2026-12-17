<?php
/**
 * Does the work of a replacement or a rollback, step by step.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Replace;

use Nakory\MediaReplacement\Cache\Purger;
use Nakory\MediaReplacement\Links\LinkUpdater;
use Nakory\MediaReplacement\Media\FileEntry;
use Nakory\MediaReplacement\Media\FileIndex;
use Nakory\MediaReplacement\Media\Library;
use Nakory\MediaReplacement\Security\FileTypes;
use Nakory\MediaReplacement\Storage\Disk;
use Nakory\MediaReplacement\Storage\Vault;
use Nakory\MediaReplacement\Storage\Version;
use Nakory\MediaReplacement\Storage\VersionRepository;
use RuntimeException;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag -- Every step may throw; advance() catches.

/**
 * Runner. The old files stay in place until the new ones are ready, so visitors never
 * meet a missing file. When something fails before that, the old state comes back.
 */
final class Runner {

	private const MAX_TRIES = 3;

	/**
	 * Constructor.
	 *
	 * @param OperationRepository $operations Operations.
	 * @param VersionRepository   $versions   Old versions.
	 * @param Vault               $vault      Protected folder.
	 * @param Library             $library    Attachments.
	 * @param FileIndex           $index      File names.
	 * @param Names               $names      Chooses names.
	 * @param LinkUpdater         $links      Updates links.
	 * @param Purger              $purger     Clears caches.
	 */
	public function __construct(
		private readonly OperationRepository $operations,
		private readonly VersionRepository $versions,
		private readonly Vault $vault,
		private readonly Library $library,
		private readonly FileIndex $index,
		private readonly Names $names,
		private readonly LinkUpdater $links,
		private readonly Purger $purger,
	) {}

	/**
	 * Works on an operation until the time is up or it is finished.
	 *
	 * @param int   $id      Operation ID.
	 * @param float $seconds Time to work.
	 * @return Operation|null Current state; null when there is no such operation.
	 */
	public function advance( int $id, float $seconds ): ?Operation {
		$this->prepare();

		$result = $this->operations->locked(
			'operation-' . $id,
			function () use ( $id, $seconds ): ?Operation {
				$operation = $this->operations->get( $id );
				$deadline  = microtime( true ) + $seconds;

				while ( $operation && Operation::RUNNING === $operation->status ) {
					// After a failure the next try waits for the next request: a database
					// that is busy for a moment must not use up all tries at once.
					if ( ! $this->step( $operation, $deadline ) || microtime( true ) >= $deadline ) {
						break;
					}
				}

				return $operation;
			}
		);

		// Somebody else (another tab, the scheduler) is working on it right now.
		return $result ?? $this->operations->get( $id );
	}

	/**
	 * Runs the current step.
	 *
	 * @param Operation $operation Operation.
	 * @param float     $deadline  Time to stop.
	 * @return bool Whether the step worked.
	 */
	private function step( Operation $operation, float $deadline ): bool {
		$early = in_array( $operation->stage, array( 'backup', 'swap', 'sizes' ), true );
		$done  = false;

		// Counted before the work: a process that dies cannot report anything. A database
		// that fails here stops the request; nothing has been changed yet.
		$tries                     = (int) ( $operation->state['tries'] ?? 0 ) + 1;
		$operation->state['tries'] = $tries;
		$this->operations->save( $operation );

		try {
			if ( $tries > self::MAX_TRIES ) {
				throw new RuntimeException( $operation->error ?: esc_html__( 'The server stopped the work several times. The file may be too large for its memory or time limit.', 'nakory-media-replacement' ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary, WordPress.Security.EscapeOutput -- Already escaped where it was thrown.
			}

			match ( $operation->stage ) {
				'backup' => $this->backup( $operation ),
				'swap'   => Operation::RESTORE === $operation->type ? $this->bring_back( $operation ) : $this->swap( $operation ),
				'sizes'  => $this->sizes( $operation ),
				'links'  => $this->links( $operation, $deadline ),
				'finish' => $this->finish( $operation ),
				default  => $this->cache( $operation ),
			};

			// A step that worked on a second try leaves no error behind.
			if ( $tries > 1 ) {
				$operation->error = '';
			}

			// The last step leaves only the numbers for the log.
			if ( ! $operation->is_finished() ) {
				$operation->state['tries'] = 0;
			}

			$done = true;
		} catch ( Throwable $error ) {
			$operation->error = wp_strip_all_tags( html_entity_decode( $error->getMessage(), ENT_QUOTES, 'UTF-8' ) );

			if ( $early ) {
				$this->undo( $operation );
			} elseif ( $operation->state['tries'] >= self::MAX_TRIES ) {
				// The new file is in place. What is left is not worth losing it: old
				// addresses redirect even when a link could not be updated.
				$operation->state['tries'] = 0;
				$this->next(
					$operation,
					array(
						'links'  => 'finish',
						'finish' => 'cache',
					)[ $operation->stage ] ?? ''
				);
			}
		}

		$this->operations->save( $operation );

		return $done;
	}

	/**
	 * Saves the current files.
	 *
	 * @param Operation $operation Operation.
	 */
	private function backup( Operation $operation ): void {
		$check = $this->library->check( $operation->attachment_id );

		if ( is_wp_error( $check ) ) {
			throw new RuntimeException( esc_html( $check->get_error_message() ) );
		}

		// The folder is noted before the copy: a try after a crash takes the version made
		// there, or clears what was left of it, and never makes a second one.
		$folder  = (string) ( $operation->state['folder'] ?? '' );
		$version = '' !== $folder ? $this->versions->in_folder( $folder ) : null;

		if ( ! $version ) {
			if ( '' !== $folder ) {
				$this->vault->delete_folder( $folder );
			}

			$operation->state['folder'] = $this->vault->folder();
			$this->operations->save( $operation );
			$operation->version_id = $this->versions->create( $operation->attachment_id, $operation->state['folder'] );
		} else {
			$operation->version_id = $version->id;
		}

		$this->next( $operation, 'swap' );
	}

	/**
	 * Puts the new file in place.
	 *
	 * @param Operation $operation Operation.
	 */
	private function swap( Operation $operation ): void {
		$old    = $this->version( $operation->version_id );
		$ids    = $this->ids( $operation );
		$staged = $this->vault->file( (string) $operation->state['file'] );

		// The file must still be the one that was checked.
		if ( ! hash_equals( (string) $operation->state['hash'], Disk::hash( $staged ) ) ) {
			throw new RuntimeException( esc_html__( 'The uploaded file is gone or was changed after the check. Upload it again.', 'nakory-media-replacement' ) );
		}

		if ( ! isset( $operation->state['map'] ) ) {
			$plan = Operation::RENAME === $operation->mode
				? $this->names->with_type( $old, (string) $operation->state['type'], $ids )
				: array(
					'base' => $this->names->base( $old ),
					'map'  => $this->names->same( $old ),
				);

			// Saved before anything changes: undo() needs it.
			$operation->state['base'] = $plan['base'];
			$operation->state['map']  = $plan['map'];
			$this->operations->save( $operation );
		}

		$base = (string) $operation->state['base'];

		foreach ( $old->files as $file ) {
			// "photo.jpg.webp" of an optimisation plugin would go on showing the old image.
			// Previews of a PDF are made under new names while the old ones exist.
			$preview = FileEntry::PART === $file['role'] && 'pdf' === FileTypes::of( $this->names->main( $old ) );

			if ( FileEntry::EXTRA === $file['role'] || $preview ) {
				Disk::delete( Library::absolute( $file['path'] ) );
			}
		}

		Disk::copy( $staged, $this->absolute( $base ) );

		foreach ( $ids as $id ) {
			delete_post_meta( $id, '_wp_attachment_metadata' );
		}

		$this->library->attach( $ids, $base, $operation->new_mime );
		$this->next( $operation, 'sizes' );
	}

	/**
	 * Puts the files of an old version in place.
	 *
	 * @param Operation $operation Operation.
	 */
	private function bring_back( Operation $operation ): void {
		$now  = $this->version( $operation->version_id );
		$then = $this->version( $operation->source_id );
		$ids  = $this->ids( $operation );

		foreach ( $then->files as $file ) {
			if ( ! hash_equals( $file['hash'], Disk::hash( $this->vault->file( $file['stored'] ) ) ) ) {
				throw new RuntimeException( esc_html__( 'The saved copy of this version is damaged, so it cannot be brought back.', 'nakory-media-replacement' ) );
			}
		}

		if ( ! isset( $operation->state['map'] ) ) {
			$map = $this->names->back_to( $now, $then, $ids );

			if ( null === $map ) {
				throw new RuntimeException( esc_html__( 'Another file now uses the name of the old version. Rename or delete that file first.', 'nakory-media-replacement' ) );
			}

			$operation->state['base'] = $this->names->base( $then );
			$operation->state['map']  = $map;
			$operation->mode          = array_filter( $map, static fn( string $new_path, string $old_path ): bool => $new_path !== $old_path, ARRAY_FILTER_USE_BOTH ) ? Operation::RENAME : Operation::OVERWRITE;
			$this->operations->save( $operation );
		}

		foreach ( $now->files as $file ) {
			if ( FileEntry::EXTRA === $file['role'] ) {
				Disk::delete( Library::absolute( $file['path'] ) );
			}
		}

		foreach ( $then->files as $file ) {
			Disk::copy( $this->vault->file( $file['stored'] ), $this->absolute( $file['path'] ) );
		}

		$this->library->apply( $ids, $then->snapshot );
		$this->next( $operation, 'sizes' );
	}

	/**
	 * Makes the image sizes and the copies under old names.
	 *
	 * @param Operation $operation Operation.
	 */
	private function sizes( Operation $operation ): void {
		$id  = $operation->attachment_id;
		$ids = $this->ids( $operation );

		if ( Operation::REPLACE === $operation->type ) {
			$file = $this->absolute( (string) $operation->state['base'] );

			// Image sizes; media.php reads the metadata of audio and video files.
			// Admin files, not loaded when the work goes on in cron or REST requests.
			if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}
			if ( ! function_exists( 'wp_read_video_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/media.php';
			}

			// After a crash WordPress goes on with the sizes that are still missing.
			if ( $operation->state['tries'] > 1 && wp_attachment_is_image( $id ) ) {
				$meta = wp_update_image_subsizes( $id );
			} else {
				$meta = wp_generate_attachment_metadata( $id, $file );
			}

			if ( is_wp_error( $meta ) ) {
				throw new RuntimeException( esc_html( $meta->get_error_message() ) );
			}

			wp_update_attachment_metadata( $id, $meta );
			$this->library->apply( array_slice( $ids, 1 ), $this->library->snapshot( $id ) );
		}

		$old  = $this->version( $operation->version_id );
		$main = $this->library->main( $id );
		$live = array();
		$keep = array();

		if ( '' === $main || ! is_file( $this->absolute( $main ) ) ) {
			throw new RuntimeException( esc_html__( 'WordPress could not process the new file.', 'nakory-media-replacement' ) );
		}

		// Aliases of a version that is brought back are part of it.
		$restored = Operation::RESTORE === $operation->type ? $this->version( $operation->source_id )->files : array();

		foreach ( $this->library->files( $id ) as $entry ) {
			if ( in_array( $entry->role, array( FileEntry::MAIN, FileEntry::PART ), true ) ) {
				$live[ $entry->key ] ??= $entry->path;
				$keep[ $entry->path ] = array( $entry->key, FileIndex::LIVE );
			}
		}

		$live['full'] = $main;

		foreach ( $restored as $file ) {
			if ( FileEntry::EXTRA !== $file['role'] ) {
				$keep[ $file['path'] ] ??= array( $file['key'], FileIndex::ALIAS );
			}
		}

		$map = (array) $operation->state['map'];

		foreach ( $this->names->linkable( $old ) as $file ) {
			$new = (string) $map[ $file['path'] ];

			if ( isset( $keep[ $new ] ) ) {
				continue;
			}

			$source = $live[ $file['key'] ] ?? $main;

			if ( FileTypes::family( FileTypes::of( $source ) ) !== FileTypes::family( FileTypes::of( $new ) ) ) {
				// Nothing can stand in for it (the preview image of a PDF that became a DOCX).
				$map[ $file['path'] ] = $main;
				continue;
			}

			Disk::copy( $this->absolute( $source ), $this->absolute( $new ) );
			$keep[ $new ] = array( $file['key'], FileIndex::ALIAS );
		}

		$operation->state['map']  = $map;
		$operation->state['keep'] = $keep;
		$operation->new_name      = wp_basename( $main );
		$operation->new_size      = (int) filesize( $this->absolute( $main ) );

		$this->next( $operation, Operation::RENAME === $operation->mode ? 'links' : 'finish' );
	}

	/**
	 * Updates links in the database.
	 *
	 * @param Operation $operation Operation.
	 * @param float     $deadline  Time to stop.
	 */
	private function links( Operation $operation, float $deadline ): void {
		$map    = array_filter( (array) $operation->state['map'], static fn( string $new_path, string $old_path ): bool => $new_path !== $old_path, ARRAY_FILTER_USE_BOTH );
		$result = $this->links->run( $map, (array) ( $operation->state['cursor'] ?? array() ), $deadline );

		$operation->links           += $result['changed'];
		$operation->state['cursor']  = $result['cursor'];
		$operation->state['share']   = $result['share'];
		$operation->state['skipped'] = (int) ( $operation->state['skipped'] ?? 0 ) + $result['skipped'];

		if ( $result['done'] ) {
			$this->next( $operation, 'finish' );
		}
	}

	/**
	 * Removes the old files and remembers their addresses.
	 *
	 * @param Operation $operation Operation.
	 */
	private function finish( Operation $operation ): void {
		$ids  = $this->ids( $operation );
		$keep = (array) $operation->state['keep'];
		$map  = (array) $operation->state['map'];
		$main = $this->library->main( $operation->attachment_id );
		$rows = array();

		foreach ( $keep as $path => list( $key, $kind ) ) {
			$rows[ $path ] = array(
				'size_key' => (string) $key,
				'kind'     => (string) $kind,
				'target'   => '',
			);
		}

		$redirect = static function ( string $path, string $target, string $key ) use ( &$rows, $main ): void {
			$rows[ $path ] ??= array(
				'size_key' => $key,
				'kind'     => FileIndex::REDIRECT,
				'target'   => isset( $rows[ $target ] ) && FileIndex::REDIRECT !== $rows[ $target ]['kind'] ? $target : $main,
			);
		};

		foreach ( $this->names->linkable( $this->version( $operation->version_id ) ) as $file ) {
			$redirect( $file['path'], (string) ( $map[ $file['path'] ] ?? $main ), $file['key'] );
		}

		// Addresses of earlier replacements lead straight to the current file.
		foreach ( $this->index->of( $ids ) as $row ) {
			$redirect( $row['path'], (string) ( $map[ $row['target'] ] ?? $row['target'] ), $row['size_key'] );
		}

		// Always a new mark, also after two replacements within one second.
		$last = max( array( 0, ...array_column( $this->index->of( $ids ), 'stamp' ) ) );
		$this->index->replace( $ids, $rows, max( time(), $last + 1 ) );

		foreach ( $this->version( $operation->version_id )->files as $file ) {
			if ( FileEntry::EXTRA !== $file['role'] && ! isset( $keep[ $file['path'] ] ) ) {
				Disk::delete( Library::absolute( $file['path'] ) );
			}
		}

		if ( ! empty( $operation->state['file'] ) ) {
			$this->vault->delete( (string) $operation->state['file'] );
			$operation->state['file'] = '';
		}

		$this->versions->prune( $ids );
		$this->next( $operation, 'cache' );
	}

	/**
	 * Clears caches and closes the operation.
	 *
	 * @param Operation $operation Operation.
	 */
	private function cache( Operation $operation ): void {
		$ids  = $this->ids( $operation );
		$urls = array_map( Library::url( ... ), array_unique( array_merge( array_keys( (array) $operation->state['keep'] ), array_keys( (array) $operation->state['map'] ) ) ) );

		array_map( 'clean_attachment_cache', $ids );
		$this->purger->purge( $ids, $urls );
		$this->next( $operation, '' );

		/**
		 * Fires after a file was replaced or rolled back.
		 *
		 * @param int[]    $ids  Attachment, then the ones that share its file (translations).
		 * @param string   $type "replace" or "restore".
		 * @param string[] $urls Addresses whose content changed.
		 */
		do_action( 'nkmr_replaced', $ids, $operation->type, $urls );
	}

	/**
	 * Goes to the next step; an empty name closes the operation.
	 *
	 * @param Operation $operation Operation.
	 * @param string    $stage     Step.
	 */
	private function next( Operation $operation, string $stage ): void {
		$operation->stage = $stage;

		if ( '' === $stage ) {
			$operation->status = Operation::DONE;
			// Only numbers for the log are needed from now on.
			$operation->state = array( 'skipped' => (int) ( $operation->state['skipped'] ?? 0 ) );
		}
	}

	/**
	 * Brings the old files back after a failure.
	 *
	 * @param Operation $operation Operation.
	 */
	private function undo( Operation $operation ): void {
		$operation->status = Operation::FAILED;

		try {
			$folder  = (string) ( $operation->state['folder'] ?? '' );
			$version = $operation->version_id > 0 ? $this->versions->get( $operation->version_id ) : null;
			// A backup that died before its ID was noted.
			$version ??= '' !== $folder ? $this->versions->in_folder( $folder ) : null;

			if ( $version ) {
				if ( isset( $operation->state['map'] ) ) {
					$this->put_back( $operation, $version );
				}

				$this->versions->delete( $version );
				$operation->version_id = 0;
			}

			if ( ! empty( $operation->state['file'] ) ) {
				$this->vault->delete( (string) $operation->state['file'] );
			}

			// What a backup that died halfway left behind.
			if ( ! $version && '' !== $folder ) {
				$this->vault->delete_folder( $folder );
			}

			$operation->state = array();
		} catch ( Throwable $error ) {
			$operation->error .= ' ' . __( 'The old file could not be put back automatically; its copy is kept in the history of this file.', 'nakory-media-replacement' );
		}
	}

	/**
	 * Restores files and data from the copy made at the beginning.
	 *
	 * @param Operation $operation Operation.
	 * @param Version   $version   Copy.
	 */
	private function put_back( Operation $operation, Version $version ): void {
		$ids  = $this->ids( $operation );
		$own  = array_column( $version->files, 'path' );
		$made = array_merge( array( (string) $operation->state['base'] ), array_values( (array) $operation->state['map'] ), array_keys( $this->library->files( $operation->attachment_id ) ) );

		if ( $operation->source_id > 0 ) {
			$made = array_merge( $made, array_column( $this->versions->get( $operation->source_id )->files ?? array(), 'path' ) );
		}

		foreach ( $version->files as $file ) {
			Disk::copy( $this->vault->file( $file['stored'] ), $this->absolute( $file['path'] ) );
		}

		$this->library->apply( $ids, $version->snapshot );

		foreach ( array_diff( array_unique( $made ), $own ) as $path ) {
			Disk::delete( Library::absolute( (string) $path ) );
		}
	}

	/**
	 * Attachments the operation changes. Fixed at the start: in the middle of the work
	 * the attachments may point to different files.
	 *
	 * @param Operation $operation Operation.
	 * @return int[]
	 */
	private function ids( Operation $operation ): array {
		return array_map( 'intval', (array) $operation->state['ids'] );
	}

	/**
	 * Version that must exist.
	 *
	 * @param int $id Version ID.
	 */
	private function version( int $id ): Version {
		$version = $this->versions->get( $id );

		if ( ! $version || ! $version->files ) {
			throw new RuntimeException( esc_html__( 'The saved version no longer exists.', 'nakory-media-replacement' ) );
		}

		return $version;
	}

	/**
	 * Absolute path that must be inside the uploads folder.
	 *
	 * @param string $path Relative path.
	 */
	private function absolute( string $path ): string {
		$file = Library::absolute( $path );

		if ( '' === $file ) {
			throw new RuntimeException( esc_html__( 'The path of the file leads out of the uploads folder.', 'nakory-media-replacement' ) );
		}

		return $file;
	}

	/**
	 * Gives the process what large images need.
	 */
	private function prepare(): void {
		ignore_user_abort( true );
		wp_raise_memory_limit( 'image' );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- May be disabled; large images need it.
		}
	}
}
