<?php
/**
 * Old versions of files: saving, finding, removing.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Storage;

use Nakory\MediaReplacement\Core\Schema;
use Nakory\MediaReplacement\Media\FileEntry;
use Nakory\MediaReplacement\Media\Library;
use Nakory\MediaReplacement\Settings\Settings;
use RuntimeException;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own table; must always be current.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Table names and lists of placeholders only.

/**
 * Version repository.
 */
final class VersionRepository {

	/**
	 * Constructor.
	 *
	 * @param Vault    $vault    Protected folder.
	 * @param Library  $library  Attachments.
	 * @param Settings $settings Settings.
	 */
	public function __construct(
		private readonly Vault $vault,
		private readonly Library $library,
		private readonly Settings $settings,
	) {}

	/**
	 * Saves the current files of an attachment.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $folder        Empty folder of the vault, from Vault::folder().
	 * @return int Version ID.
	 * @throws RuntimeException When not everything could be saved; nothing is left behind then.
	 * @throws Throwable        Whatever the storage reports.
	 */
	public function create( int $attachment_id, string $folder ): int {
		global $wpdb;

		$main     = $this->library->main( $attachment_id );
		$snapshot = $this->library->snapshot( $attachment_id );
		$meta     = $snapshot['meta']['_wp_attachment_metadata'] ?? null;
		$files    = array();
		$size     = 0;

		try {
			foreach ( $this->library->files( $attachment_id ) as $entry ) {
				$stored  = $this->vault->store( $folder, Library::absolute( $entry->path ) );
				$files[] = array(
					'path'   => $entry->path,
					'key'    => $entry->key,
					'role'   => $entry->role,
					'stored' => $stored['name'],
					'size'   => $stored['size'],
					'hash'   => $stored['hash'],
				);

				if ( FileEntry::MAIN === $entry->role ) {
					$size = $stored['size'];
				}
			}

			$saved = $files ? $wpdb->insert(
				Schema::versions(),
				array(
					'attachment_id' => $attachment_id,
					'folder'        => $folder,
					'file_name'     => mb_substr( wp_basename( $main ), 0, 255 ),
					'mime'          => $snapshot['mime'],
					'size'          => $size,
					'width'         => is_array( $meta ) ? (int) ( $meta['width'] ?? 0 ) : 0,
					'height'        => is_array( $meta ) ? (int) ( $meta['height'] ?? 0 ) : 0,
					// Camera data may hold bytes that are not valid text.
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Binary-safe storage, see manifest().
					'manifest'      => base64_encode( serialize( compact( 'files', 'snapshot' ) ) ),
					'created_at'    => current_time( 'mysql', true ),
				)
			) : false;

			if ( ! $saved ) {
				throw new RuntimeException( esc_html__( 'The old version of the file could not be saved. Nothing was changed.', 'nakory-media-replacement' ) );
			}
		} catch ( Throwable $error ) {
			$this->vault->delete_folder( $folder );

			throw $error;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Finds a version.
	 *
	 * @param int $id Version ID.
	 */
	public function get( int $id ): ?Version {
		global $wpdb;

		$table = Schema::versions();
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A );

		return is_array( $row ) ? $this->from_row( $row ) : null;
	}

	/**
	 * The version stored in a folder of the vault.
	 *
	 * @param string $folder Folder.
	 */
	public function in_folder( string $folder ): ?Version {
		global $wpdb;

		$table = Schema::versions();
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE folder = %s LIMIT 1', $table, $folder ), ARRAY_A );

		return is_array( $row ) ? $this->from_row( $row ) : null;
	}

	/**
	 * Versions of attachments, newest first.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return Version[]
	 */
	public function of( array $ids ): array {
		global $wpdb;

		$table = Schema::versions();
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $ids ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE attachment_id IN ({$marks}) ORDER BY id DESC", $table, ...$ids ), ARRAY_A ) : array();

		return array_map( $this->from_row( ... ), (array) $rows );
	}

	/**
	 * Which of the versions still exist.
	 *
	 * @param int[] $ids Version IDs.
	 * @return int[]
	 */
	public function existing( array $ids ): array {
		global $wpdb;

		$table = Schema::versions();
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		return $ids ? array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE id IN ({$marks})", $table, ...$ids ) ) ) : array();
	}

	/**
	 * Deletes a version with its files.
	 *
	 * @param Version $version Version.
	 */
	public function delete( Version $version ): void {
		global $wpdb;

		$wpdb->delete( Schema::versions(), array( 'id' => $version->id ), array( '%d' ) );
		$this->vault->delete_folder( $version->folder );
	}

	/**
	 * Deletes the versions of attachments above the limit of the settings.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	public function prune( array $ids ): void {
		foreach ( array_slice( $this->of( $ids ), $this->settings->versions_limit() ) as $version ) {
			$this->delete( $version );
		}
	}

	/**
	 * Deletes versions older than the settings allow, except the ones in use.
	 *
	 * @param int[] $keep Version IDs running operations need.
	 */
	public function expire( array $keep ): void {
		global $wpdb;

		$days = $this->settings->versions_days();

		if ( 0 === $days ) {
			return;
		}

		$table = Schema::versions();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE created_at < %s ORDER BY id LIMIT 200', $table, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ), ARRAY_A );

		foreach ( (array) $rows as $row ) {
			$version = $this->from_row( $row );

			if ( ! in_array( $version->id, $keep, true ) ) {
				$this->delete( $version );
			}
		}
	}

	/**
	 * Gives the versions of an attachment to another one that shares its file.
	 *
	 * @param int $from Attachment that goes away.
	 * @param int $to   Attachment that stays.
	 */
	public function hand_over( int $from, int $to ): void {
		global $wpdb;

		$wpdb->update( Schema::versions(), array( 'attachment_id' => $to ), array( 'attachment_id' => $from ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * Builds the object from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function from_row( array $row ): Version {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Own data; objects are never created.
		$manifest = unserialize( (string) base64_decode( (string) $row['manifest'], true ), array( 'allowed_classes' => false ) );
		$manifest = is_array( $manifest ) ? $manifest : array();

		return new Version(
			(int) $row['id'],
			(int) $row['attachment_id'],
			(string) $row['folder'],
			(string) $row['file_name'],
			(string) $row['mime'],
			(int) $row['size'],
			(int) $row['width'],
			(int) $row['height'],
			(array) ( $manifest['files'] ?? array() ),
			(array) ( $manifest['snapshot'] ?? array() ),
			(string) $row['created_at'],
		);
	}
}
