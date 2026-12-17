<?php
/**
 * REST routes of the replacement window.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Rest;

use Nakory\MediaReplacement\Core\Access;
use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Links\Usage;
use Nakory\MediaReplacement\Media\Library;
use Nakory\MediaReplacement\Replace\Operation;
use Nakory\MediaReplacement\Replace\OperationRepository;
use Nakory\MediaReplacement\Replace\Service;
use Nakory\MediaReplacement\Security\FileTypes;
use Nakory\MediaReplacement\Storage\Version;
use Nakory\MediaReplacement\Storage\VersionRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Controller. Every route checks the right to replace this very file. Requests from a
 * browser carry the REST nonce, so another site cannot send them.
 */
final class Controller implements Hookable {

	public const REST_NAMESPACE = 'nkmr/v1';

	/**
	 * Constructor.
	 *
	 * @param Service             $service    Replacements.
	 * @param OperationRepository $operations Operations.
	 * @param VersionRepository   $versions   Old versions.
	 * @param Library             $library    Attachments.
	 * @param Usage               $usage      Finds where a file is used.
	 */
	public function __construct(
		private readonly Service $service,
		private readonly OperationRepository $operations,
		private readonly VersionRepository $versions,
		private readonly Library $library,
		private readonly Usage $usage,
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public function routes(): void {
		$attachment = fn( WP_REST_Request $request ): bool => Access::can_replace( (int) $request['id'] );
		// A record that is gone: users who may replace files get "not found" from the callback.
		$operation = function ( WP_REST_Request $request ): bool {
			$found = $this->operations->get( (int) $request['id'] );

			return $found ? $this->can_run( $found ) : current_user_can( Access::REPLACE );
		};
		$version   = function ( WP_REST_Request $request ): bool {
			$found = $this->versions->get( (int) $request['id'] );

			return $found ? Access::can_replace( $found->attachment_id ) : current_user_can( Access::REPLACE );
		};

		$this->route( 'attachments', '', WP_REST_Server::READABLE, $this->info( ... ), $attachment );
		$this->route( 'attachments', '/file', WP_REST_Server::CREATABLE, $this->upload( ... ), $attachment );
		$this->route( 'attachments', '/usage', WP_REST_Server::CREATABLE, $this->usage( ... ), $attachment );
		$this->route( 'operations', '', WP_REST_Server::DELETABLE, $this->cancel( ... ), $operation );
		$this->route( 'operations', '/start', WP_REST_Server::CREATABLE, $this->start( ... ), $operation );
		$this->route( 'operations', '/run', WP_REST_Server::CREATABLE, $this->run( ... ), $operation );
		$this->route( 'versions', '/restore', WP_REST_Server::CREATABLE, $this->restore( ... ), $version );
	}

	/**
	 * Registers one route.
	 *
	 * @param string   $type       "attachments", "operations" or "versions".
	 * @param string   $action     Rest of the path.
	 * @param string   $methods    HTTP methods.
	 * @param callable $callback   Answers the request.
	 * @param callable $permission Checks the user.
	 */
	private function route( string $type, string $action, string $methods, callable $callback, callable $permission ): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $type . '/(?P<id>\d{1,18})' . $action,
			array(
				'methods'             => $methods,
				'callback'            => $callback,
				'permission_callback' => $permission,
				'args'                => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * Whether the current user may work with an operation. An uploaded file that waits
	 * for confirmation belongs to the user who uploaded it.
	 *
	 * @param Operation $operation Operation.
	 */
	private function can_run( Operation $operation ): bool {
		return Access::can_replace( $operation->attachment_id )
			&& ( Operation::STAGED !== $operation->status || get_current_user_id() === $operation->user_id );
	}

	/**
	 * Current file and its history.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function info( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id    = (int) $request['id'];
		$check = $this->library->check( $id );

		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$ids     = $this->library->group( $id );
		$running = $this->operations->running( $ids );

		return $this->answer(
			array(
				'file'     => $this->file( $id ),
				'versions' => array_map( $this->version( ... ), $this->versions->of( $ids ) ),
				'running'  => $running ? $this->operation( $running ) : null,
			)
		);
	}

	/**
	 * Takes and checks a new file.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function upload( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$file = $request->get_file_params()['file'] ?? null;

		if ( ! is_array( $file ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_string( $file['name'] ?? null ) ) {
			// PHP drops the whole request when it is larger than post_max_size.
			return new WP_Error( 'nkmr_no_file', __( 'The server did not receive the file. It may be larger than the server allows.', 'nakory-media-replacement' ), array( 'status' => 400 ) );
		}

		/** This filter is documented in wp-admin/includes/file.php */
		$file  = apply_filters( 'wp_handle_upload_prefilter', $file ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Security plugins check uploads here.
		$error = $file['error'] ?? UPLOAD_ERR_NO_FILE;

		if ( is_string( $error ) && ! is_numeric( $error ) ) {
			return new WP_Error( 'nkmr_refused', wp_strip_all_tags( $error ), array( 'status' => 422 ) );
		}

		if ( UPLOAD_ERR_OK !== (int) $error || ! is_uploaded_file( $file['tmp_name'] ) ) {
			$large = in_array( (int) $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true );

			return new WP_Error(
				'nkmr_upload',
				$large ? __( 'The file is larger than the server allows.', 'nakory-media-replacement' ) : __( 'The file was not uploaded completely. Try again.', 'nakory-media-replacement' ),
				array( 'status' => $large ? 413 : 400 )
			);
		}

		$id        = (int) $request['id'];
		$operation = $this->service->stage( $id, $file['tmp_name'], $file['name'], get_current_user_id() );

		if ( is_wp_error( $operation ) ) {
			return $operation;
		}

		$old = $this->file( $id );
		$new = array(
			'name'   => $operation->new_name,
			'type'   => strtoupper( (string) $operation->state['type'] ),
			'size'   => (string) size_format( $operation->new_size, 1 ),
			'width'  => (int) $operation->state['width'],
			'height' => (int) $operation->state['height'],
		);

		return $this->answer(
			array(
				'operation' => $this->operation( $operation ),
				'old'       => $old,
				'new'       => $new,
				'warnings'  => $this->warnings( $old, $new ),
			)
		);
	}

	/**
	 * What the user should know before the replacement.
	 *
	 * @param array<string, mixed> $current  Current file.
	 * @param array<string, mixed> $incoming New file.
	 * @return string[]
	 */
	private function warnings( array $current, array $incoming ): array {
		$warnings = array();

		if ( $current['width'] > 0 && $current['height'] > 0 && $incoming['width'] > 0 && $incoming['height'] > 0 ) {
			$before = $current['width'] / $current['height'];
			$after  = $incoming['width'] / $incoming['height'];

			if ( abs( $before - $after ) / $before > 0.02 ) {
				$warnings[] = __( 'The new image has other proportions. It may look cropped or stretched where the size is fixed.', 'nakory-media-replacement' );
			}

			if ( $incoming['width'] < $current['width'] * 0.9 ) {
				$warnings[] = __( 'The new image is smaller than the current one and may look blurred.', 'nakory-media-replacement' );
			}
		}

		return $warnings;
	}

	/**
	 * Searches for places where a file is used; called again until it is done.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function usage( WP_REST_Request $request ): WP_REST_Response {
		$cursor = (array) $request['cursor'];
		$cursor = array(
			'source' => absint( $cursor['source'] ?? 0 ),
			'last'   => absint( $cursor['last'] ?? 0 ),
		);

		return $this->answer( $this->usage->run( (int) $request['id'], $cursor, microtime( true ) + 4 ) );
	}

	/**
	 * Starts a confirmed replacement.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function start( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$operation = $this->operations->get( (int) $request['id'] );

		return $this->respond( $operation ? $this->service->start( $operation ) : $this->gone() );
	}

	/**
	 * Works on an operation for a few seconds.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function run( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// One step a request at least; short ones, so the progress moves.
		try {
			$operation = $this->service->advance( (int) $request['id'], 0.5 );
		} catch ( \Throwable ) {
			// The database failed for a moment; the window asks again.
			return new WP_Error( 'nkmr_retry', __( 'The server is busy. Trying again…', 'nakory-media-replacement' ), array( 'status' => 503 ) );
		}

		return $this->respond( $operation ?? $this->gone() );
	}

	/**
	 * Drops an uploaded file.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function cancel( WP_REST_Request $request ): WP_REST_Response {
		$operation = $this->operations->get( (int) $request['id'] );

		// Already gone (another tab, the daily clean-up): nothing is left to cancel.
		if ( $operation ) {
			$this->service->cancel( $operation );
		}

		return $this->answer( array( 'cancelled' => true ) );
	}

	/**
	 * Starts a rollback.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$version = $this->versions->get( (int) $request['id'] );

		return $this->respond( $version ? $this->service->restore( $version, get_current_user_id() ) : new WP_Error( 'nkmr_no_version', __( 'This version is no longer stored.', 'nakory-media-replacement' ), array( 'status' => 404 ) ) );
	}

	/**
	 * Answer for an operation that no longer exists.
	 */
	private function gone(): WP_Error {
		return new WP_Error( 'nkmr_gone', __( 'This replacement no longer exists.', 'nakory-media-replacement' ), array( 'status' => 404 ) );
	}

	/**
	 * Answer with the state of an operation.
	 *
	 * @param Operation|WP_Error $result Operation or error.
	 */
	private function respond( Operation|WP_Error $result ): WP_REST_Response|WP_Error {
		return is_wp_error( $result ) ? $result : $this->answer( array( 'operation' => $this->operation( $result ) ) );
	}

	/**
	 * Answer that no cache may keep.
	 *
	 * @param array<string, mixed> $data Data.
	 */
	private function answer( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}

	/**
	 * Operation for the script. Paths and hashes stay on the server.
	 *
	 * @param Operation $operation Operation.
	 * @return array<string, mixed>
	 */
	private function operation( Operation $operation ): array {
		$done = Operation::DONE === $operation->status;

		return array(
			'id'         => $operation->id,
			'attachment' => $operation->attachment_id,
			'type'       => $operation->type,
			'mode'       => $operation->mode,
			'status'     => $operation->status,
			'stage'      => $operation->stage,
			'progress'   => $operation->progress(),
			'error'      => $operation->error,
			'links'      => $operation->links,
			'skipped'    => (int) ( $operation->state['skipped'] ?? 0 ),
			'version'    => $done ? $operation->version_id : 0,
			'url'        => $done ? (string) wp_get_attachment_url( $operation->attachment_id ) : '',
			// Files the browser must load anew.
			'files'      => $done ? array_values( array_map( Library::url( ... ), array_keys( $this->library->files( $operation->attachment_id ) ) ) ) : array(),
		);
	}

	/**
	 * Current file of an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	private function file( int $id ): array {
		$main = $this->library->main( $id );
		$type = FileTypes::of( $main );
		$meta = wp_get_attachment_metadata( $id, true );
		$path = Library::absolute( $main );

		return array(
			'id'      => $id,
			'name'    => wp_basename( $main ),
			'family'  => FileTypes::family( $type ),
			'type'    => strtoupper( pathinfo( $main, PATHINFO_EXTENSION ) ),
			'size'    => (string) size_format( (int) filesize( $path ), 1 ),
			'width'   => is_array( $meta ) ? (int) ( $meta['width'] ?? 0 ) : 0,
			'height'  => is_array( $meta ) ? (int) ( $meta['height'] ?? 0 ) : 0,
			'preview' => 'image' === FileTypes::family( $type ) ? add_query_arg( 'ver', (int) filemtime( $path ), Library::url( $main ) ) : '',
		);
	}

	/**
	 * Saved version for the script.
	 *
	 * @param Version $version Version.
	 * @return array<string, mixed>
	 */
	private function version( Version $version ): array {
		return array(
			'id'     => $version->id,
			'name'   => $version->file_name,
			'size'   => (string) size_format( $version->size, 1 ),
			'width'  => $version->width,
			'height' => $version->height,
			'date'   => (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $version->created_at . ' UTC' ) ),
		);
	}
}
