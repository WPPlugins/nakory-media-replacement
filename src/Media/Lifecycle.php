<?php
/**
 * Keeps the data of the plugin in step with the media library.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Media;

use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Replace\Operation;
use Nakory\MediaReplacement\Replace\OperationRepository;
use Nakory\MediaReplacement\Storage\Disk;
use Nakory\MediaReplacement\Storage\VersionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Deleted attachments and reserved names.
 */
final class Lifecycle implements Hookable {

	/** A replacement that has not moved for this long does not hold its attachment. */
	private const STUCK_AFTER = 10 * MINUTE_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param Library             $library  Attachments.
	 * @param FileIndex           $index    File names.
	 * @param VersionRepository   $versions   Old versions.
	 * @param OperationRepository $operations Replacements.
	 */
	public function __construct(
		private readonly Library $library,
		private readonly FileIndex $index,
		private readonly VersionRepository $versions,
		private readonly OperationRepository $operations,
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_filter( 'pre_delete_attachment', array( $this, 'hold' ), 10, 2 );
		add_action( 'delete_attachment', array( $this, 'forget' ) );
		add_filter( 'wp_unique_filename', array( $this, 'reserve' ), 20, 3 );
	}

	/**
	 * An attachment whose file is being replaced right now is not deleted: the work
	 * would go on without its old version and leave files behind.
	 *
	 * @param mixed $check Decision of another plugin; null to go on.
	 * @param mixed $post  Attachment.
	 * @return mixed False keeps the attachment.
	 */
	public function hold( $check, $post ) {
		if ( null !== $check || ! $post instanceof \WP_Post ) {
			return $check;
		}

		$running = $this->operations->running( $this->library->group( $post->ID ) );

		// One that has not moved for long is stuck (no scheduler on the site): it is
		// closed in forget() instead of keeping the attachment forever.
		return $running && (int) strtotime( $running->updated_at . ' UTC' ) > time() - self::STUCK_AFTER ? false : $check;
	}

	/**
	 * An attachment is deleted for good: its old versions and copies go with it, unless
	 * a translation still uses the same file.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function forget( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		$others        = array_values( array_diff( $this->library->group( $attachment_id ), array( $attachment_id ) ) );

		if ( $others ) {
			$this->index->hand_over( $attachment_id, $others[0] );
			$this->versions->hand_over( $attachment_id, $others[0] );

			return;
		}

		$stuck = $this->operations->running( array( $attachment_id ) );

		if ( $stuck ) {
			$stuck->status = Operation::FAILED;
			$stuck->error  = __( 'The file was deleted before the work was finished.', 'nakory-media-replacement' );
			$this->operations->save( $stuck );
		}

		foreach ( $this->index->of( array( $attachment_id ) ) as $row ) {
			if ( FileIndex::ALIAS === $row['kind'] ) {
				Disk::delete( Library::absolute( $row['path'] ) );
			}
		}

		$this->index->forget( array( $attachment_id ) );
		$this->index->refresh_flag();

		foreach ( $this->versions->of( array( $attachment_id ) ) as $version ) {
			$this->versions->delete( $version );
		}
	}

	/**
	 * A new upload must not take an old name that redirects to a replaced file: the old
	 * links would show the wrong file, and a rollback would have nowhere to go.
	 *
	 * @param string $filename Name WordPress has chosen.
	 * @param string $ext      Extension with the dot.
	 * @param string $dir      Folder.
	 * @return string
	 */
	public function reserve( $filename, $ext, $dir ) {
		$base = trailingslashit( wp_normalize_path( (string) wp_get_upload_dir()['basedir'] ) );
		$dir  = trailingslashit( wp_normalize_path( (string) $dir ) );

		if ( ! FileIndex::has_files() || ! str_starts_with( $dir, $base ) ) {
			return $filename;
		}

		$folder = substr( $dir, strlen( $base ) );
		$stem   = '' !== (string) $ext ? substr( (string) $filename, 0, -strlen( (string) $ext ) ) : (string) $filename;
		$name   = (string) $filename;
		$number = 1;

		while ( FileIndex::REDIRECT === ( $this->index->find( array( $folder . $name ) )[ $folder . $name ]['kind'] ?? '' ) || ( $name !== $filename && file_exists( $dir . $name ) ) ) {
			$name = $stem . '-r' . $number . $ext;
			++$number;
		}

		return $name;
	}
}
