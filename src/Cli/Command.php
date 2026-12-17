<?php
/**
 * WP-CLI commands.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Cli;

use Nakory\MediaReplacement\Media\Library;
use Nakory\MediaReplacement\Replace\Operation;
use Nakory\MediaReplacement\Replace\Service;
use Nakory\MediaReplacement\Storage\VersionRepository;
use WP_CLI;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces files of the media library and rolls replacements back.
 */
final class Command {

	/**
	 * Constructor.
	 *
	 * @param Service           $service  Replacements.
	 * @param VersionRepository $versions Old versions.
	 * @param Library           $library  Attachments.
	 */
	public function __construct(
		private readonly Service $service,
		private readonly VersionRepository $versions,
		private readonly Library $library,
	) {}

	/**
	 * Replaces the file of an attachment.
	 *
	 * The new file goes through the same checks as in the admin panel.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID.
	 *
	 * <file>
	 * : Path of the new file.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nakory-media replace 123 ./new-logo.png --yes
	 *
	 * @param string[]              $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 */
	public function replace( array $args, array $assoc ): void {
		$id = $this->attachment( $args[0] );

		if ( ! is_file( $args[1] ) ) {
			WP_CLI::error( sprintf( 'File not found: %s', $args[1] ) );
		}

		$operation = $this->unwrap( $this->service->stage( $id, $args[1], wp_basename( $args[1] ), get_current_user_id() ) );

		WP_CLI::log( sprintf( '%s (%s) -> %s (%s), %s', $operation->old_name, size_format( $operation->old_size ), $operation->new_name, size_format( $operation->new_size ), Operation::RENAME === $operation->mode ? 'new address, links are updated' : 'same address' ) );
		WP_CLI::confirm( 'Replace the file?', $assoc );

		$this->run( $this->unwrap( $this->service->start( $operation ) ) );
	}

	/**
	 * Brings an old version of a file back.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID.
	 *
	 * [--version-id=<version>]
	 * : Version from "wp nakory-media history". The newest one by default.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nakory-media rollback 123 --yes
	 *
	 * @param string[]              $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 */
	public function rollback( array $args, array $assoc ): void {
		$id      = $this->attachment( $args[0] );
		$wanted  = (int) ( $assoc['version-id'] ?? 0 );
		$version = null;

		foreach ( $this->versions->of( $this->library->group( $id ) ) as $candidate ) {
			if ( 0 === $wanted || $candidate->id === $wanted ) {
				$version = $candidate;
				break;
			}
		}

		if ( ! $version ) {
			WP_CLI::error( 'There is no such version of this file.' );
		}

		WP_CLI::confirm( sprintf( 'Bring back %s (%s) of %s UTC?', $version->file_name, size_format( $version->size ), $version->created_at ), $assoc );

		$this->run( $this->unwrap( $this->service->restore( $version, get_current_user_id() ) ) );
	}

	/**
	 * Lists the saved versions of a file.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - ids
	 * ---
	 *
	 * @param string[]              $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 */
	public function history( array $args, array $assoc ): void {
		$rows = array();

		foreach ( $this->versions->of( $this->library->group( $this->attachment( $args[0] ) ) ) as $version ) {
			$rows[] = array(
				'id'       => $version->id,
				'file'     => $version->file_name,
				'type'     => $version->mime,
				'size'     => $version->size,
				'replaced' => $version->created_at,
			);
		}

		$format = $assoc['format'] ?? 'table';

		WP_CLI\Utils\format_items( $format, 'ids' === $format ? array_column( $rows, 'id' ) : $rows, array( 'id', 'file', 'type', 'size', 'replaced' ) );
	}

	/**
	 * Works on an operation until it is finished.
	 *
	 * @param Operation $operation Operation.
	 */
	private function run( Operation $operation ): void {
		$progress = WP_CLI\Utils\make_progress_bar( 'Working', 100 );
		$shown    = 0;

		do {
			$before    = $operation->stage . '-' . $operation->progress();
			$operation = $this->service->advance( $operation->id, 5 );

			if ( ! $operation ) {
				WP_CLI::error( 'The operation no longer exists.' );
			}

			$progress->tick( max( 0, $operation->progress() - $shown ) );
			$shown = max( $shown, $operation->progress() );

			// Nothing moved: the scheduler holds the operation right now.
			if ( ! $operation->is_finished() && $operation->stage . '-' . $operation->progress() === $before ) {
				usleep( 500000 );
			}
		} while ( ! $operation->is_finished() );

		$progress->finish();

		if ( Operation::DONE !== $operation->status ) {
			WP_CLI::error( $operation->error );
		}

		if ( '' !== $operation->error ) {
			WP_CLI::warning( $operation->error );
		}

		WP_CLI::success( sprintf( 'Done: %s. Updated places with links: %d.', wp_get_attachment_url( $operation->attachment_id ), $operation->links ) );
	}

	/**
	 * Attachment ID that exists.
	 *
	 * @param string $id Argument.
	 */
	private function attachment( string $id ): int {
		if ( 'attachment' !== get_post_type( (int) $id ) ) {
			WP_CLI::error( sprintf( 'There is no attachment with the ID %s.', $id ) );
		}

		return (int) $id;
	}

	/**
	 * Stops on an error.
	 *
	 * @param Operation|WP_Error $result Result.
	 */
	private function unwrap( Operation|WP_Error $result ): Operation {
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		return $result;
	}
}
