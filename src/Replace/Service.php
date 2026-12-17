<?php
/**
 * Starts replacements and rollbacks; everything else of the plugin goes through here.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Replace;

use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Core\Installer;
use Nakory\MediaReplacement\Media\Library;
use Nakory\MediaReplacement\Security\FileTypes;
use Nakory\MediaReplacement\Security\FileValidator;
use Nakory\MediaReplacement\Storage\Disk;
use Nakory\MediaReplacement\Storage\Vault;
use Nakory\MediaReplacement\Storage\Version;
use Nakory\MediaReplacement\Storage\VersionRepository;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Service. It checks files, not people: who may do what is decided by the callers.
 */
final class Service implements Hookable {

	/** How long an uploaded file waits for the confirmation. */
	private const STAGED_FOR = HOUR_IN_SECONDS;

	/** An operation nobody touched for this long is taken over by the scheduler. */
	private const ABANDONED_AFTER = MINUTE_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param OperationRepository $operations Operations.
	 * @param VersionRepository   $versions   Old versions.
	 * @param Vault               $vault      Protected folder.
	 * @param Library             $library    Attachments.
	 * @param FileValidator       $validator  Checks files.
	 * @param Runner              $runner     Does the work.
	 */
	public function __construct(
		private readonly OperationRepository $operations,
		private readonly VersionRepository $versions,
		private readonly Vault $vault,
		private readonly Library $library,
		private readonly FileValidator $validator,
		private readonly Runner $runner,
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( Installer::RESUME_HOOK, array( $this, 'resume' ) );
		add_action( Installer::CLEANUP_HOOK, array( $this, 'clean_up' ) );
	}

	/**
	 * Checks a new file and keeps it until the user confirms the replacement.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $path          New file (copied, never moved).
	 * @param string $name          Its name.
	 * @param int    $user_id       User.
	 * @return Operation|WP_Error
	 */
	public function stage( int $attachment_id, string $path, string $name, int $user_id ): Operation|WP_Error {
		$check = $this->library->check( $attachment_id );

		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$main   = $this->library->main( $attachment_id );
		$type   = FileTypes::of( $main );
		$stored = '';

		if ( '' === $type ) {
			return new WP_Error( 'nkmr_unknown_type', __( 'Files of this type cannot be replaced.', 'nakory-media-replacement' ), array( 'status' => 422 ) );
		}

		try {
			$stored    = $this->vault->stage( $path );
			$file      = $this->vault->file( $stored );
			$candidate = $this->validator->check( $file, $name, FileTypes::family( $type ) );

			if ( is_wp_error( $candidate ) ) {
				$this->vault->delete( $stored );

				return $candidate;
			}

			$operation                = new Operation();
			$operation->attachment_id = $attachment_id;
			$operation->user_id       = $user_id;
			$operation->mode          = $candidate->type === $type ? Operation::OVERWRITE : Operation::RENAME;
			$operation->old_name      = wp_basename( $main );
			$operation->new_name      = $candidate->name;
			$operation->old_mime      = (string) get_post_mime_type( $attachment_id );
			$operation->new_mime      = $candidate->mime;
			$operation->old_size      = (int) filesize( Library::absolute( $main ) );
			$operation->new_size      = $candidate->size;
			$operation->state         = array(
				'file'   => $stored,
				'hash'   => Disk::hash( $file ),
				'type'   => $candidate->type,
				'width'  => $candidate->width,
				'height' => $candidate->height,
			);

			$this->operations->save( $operation );

			return $operation;
		} catch ( Throwable $error ) {
			if ( '' !== $stored ) {
				$this->vault->delete( $stored );
			}

			return $this->failure( $error );
		}
	}

	/**
	 * Starts a confirmed replacement.
	 *
	 * @param Operation $operation Staged operation.
	 * @return Operation|WP_Error
	 */
	public function start( Operation $operation ): Operation|WP_Error {
		if ( Operation::STAGED !== $operation->status ) {
			return new WP_Error( 'nkmr_status', __( 'This replacement was already started or cancelled.', 'nakory-media-replacement' ), array( 'status' => 409 ) );
		}

		return $this->launch( $operation );
	}

	/**
	 * Starts a rollback.
	 *
	 * @param Version $version Version to bring back.
	 * @param int     $user_id User.
	 * @return Operation|WP_Error
	 */
	public function restore( Version $version, int $user_id ): Operation|WP_Error {
		$check = $this->library->check( $version->attachment_id );

		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$main                     = $this->library->main( $version->attachment_id );
		$operation                = new Operation();
		$operation->attachment_id = $version->attachment_id;
		$operation->user_id       = $user_id;
		$operation->type          = Operation::RESTORE;
		$operation->source_id     = $version->id;
		$operation->old_name      = wp_basename( $main );
		$operation->new_name      = $version->file_name;
		$operation->old_mime      = (string) get_post_mime_type( $version->attachment_id );
		$operation->new_mime      = $version->mime;
		$operation->old_size      = (int) filesize( Library::absolute( $main ) );
		$operation->new_size      = $version->size;

		return $this->launch( $operation );
	}

	/**
	 * Goes on with an operation.
	 *
	 * @param int   $id      Operation ID.
	 * @param float $seconds Time to work.
	 */
	public function advance( int $id, float $seconds ): ?Operation {
		return $this->runner->advance( $id, $seconds );
	}

	/**
	 * Drops a file that was uploaded but not confirmed.
	 *
	 * @param Operation $operation Staged operation.
	 */
	public function cancel( Operation $operation ): void {
		if ( Operation::STAGED !== $operation->status ) {
			return;
		}

		$this->vault->delete( (string) ( $operation->state['file'] ?? '' ) );
		$this->operations->delete( $operation->id );
	}

	/**
	 * Goes on with operations whose browser tab was closed (scheduler).
	 */
	public function resume(): void {
		foreach ( $this->operations->idle( Operation::RUNNING, self::ABANDONED_AFTER ) as $operation ) {
			try {
				$this->advance( $operation->id, 20 );
			} catch ( Throwable ) {
				// The database failed for a moment; the next run goes on with it.
				continue;
			}
		}

		if ( $this->operations->idle( Operation::RUNNING, -MINUTE_IN_SECONDS ) ) {
			$this->schedule();
		}
	}

	/**
	 * Daily clean-up.
	 */
	public function clean_up(): void {
		$this->resume();

		foreach ( $this->operations->idle( Operation::STAGED, self::STAGED_FOR ) as $operation ) {
			$this->cancel( $operation );
		}

		$busy = array();

		foreach ( $this->operations->idle( Operation::RUNNING, -MINUTE_IN_SECONDS ) as $operation ) {
			array_push( $busy, $operation->version_id, $operation->source_id );
		}

		$this->versions->expire( $busy );

		if ( ! $busy ) {
			$this->vault->sweep( 2 * self::STAGED_FOR );
		}
	}

	/**
	 * Marks an operation as running, unless another one works on the same file.
	 *
	 * @param Operation $operation Operation.
	 * @return Operation|WP_Error
	 */
	private function launch( Operation $operation ): Operation|WP_Error {
		$ids = $this->library->group( $operation->attachment_id );

		try {
			$started = $this->operations->locked(
				'launch-' . min( $ids ),
				function () use ( $operation, $ids ): bool {
					// Read again under the lock: a double click must not start it twice.
					$current = $operation->id > 0 ? $this->operations->get( $operation->id ) : $operation;

					if ( ! $current || Operation::STAGED !== $current->status || $this->operations->running( $ids ) ) {
						return false;
					}

					$operation->status       = Operation::RUNNING;
					$operation->stage        = 'backup';
					$operation->state['ids'] = $ids;
					$this->operations->save( $operation );

					return true;
				}
			);
		} catch ( Throwable $error ) {
			return $this->failure( $error );
		}

		if ( true !== $started ) {
			return new WP_Error( 'nkmr_busy', __( 'This file is being replaced right now. Wait until it is finished.', 'nakory-media-replacement' ), array( 'status' => 409 ) );
		}

		$this->schedule();

		return $operation;
	}

	/**
	 * Plans a check for abandoned operations.
	 */
	private function schedule(): void {
		if ( ! wp_next_scheduled( Installer::RESUME_HOOK ) ) {
			wp_schedule_single_event( time() + 2 * self::ABANDONED_AFTER, Installer::RESUME_HOOK );
		}
	}

	/**
	 * Error for the user.
	 *
	 * @param Throwable $error What happened.
	 */
	private function failure( Throwable $error ): WP_Error {
		return new WP_Error( 'nkmr_failed', html_entity_decode( $error->getMessage(), ENT_QUOTES, 'UTF-8' ), array( 'status' => 500 ) );
	}
}
