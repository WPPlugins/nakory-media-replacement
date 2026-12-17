<?php
/**
 * A replacement or a rollback.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Replace;

defined( 'ABSPATH' ) || exit;

/**
 * Row of the operations table. It is also the state of the work: a broken connection
 * or a closed tab does not lose anything, the next step starts from here.
 */
final class Operation {

	public const REPLACE = 'replace';
	public const RESTORE = 'restore';

	/** The URL stays: the new file has the type of the old one. */
	public const OVERWRITE = 'overwrite';

	/** The extension changes: links are updated and old addresses redirect. */
	public const RENAME = 'rename';

	// A cancelled operation is deleted, so it has no status of its own.
	public const STAGED  = 'staged';
	public const RUNNING = 'running';
	public const DONE    = 'done';
	public const FAILED  = 'failed';

	public int $id            = 0;
	public int $attachment_id = 0;
	public int $user_id       = 0;
	public string $type       = self::REPLACE;
	public string $status     = self::STAGED;
	public string $stage      = '';
	public string $mode       = self::OVERWRITE;

	/** Version with the files as they were before this operation. */
	public int $version_id = 0;

	/** Version a rollback brings back. */
	public int $source_id = 0;

	public string $old_name = '';
	public string $new_name = '';
	public string $old_mime = '';
	public string $new_mime = '';
	public int $old_size    = 0;
	public int $new_size    = 0;

	/** Places in the database whose links were updated. */
	public int $links = 0;

	/**
	 * Data of the steps.
	 *
	 * @var array<string, mixed>
	 */
	public array $state = array();

	public string $error      = '';
	public string $created_at = '';
	public string $updated_at = '';

	/**
	 * Builds the object from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$operation = new self();

		foreach ( array( 'id', 'attachment_id', 'user_id', 'version_id', 'source_id', 'old_size', 'new_size', 'links' ) as $key ) {
			$operation->$key = (int) ( $row[ $key ] ?? 0 );
		}

		foreach ( array( 'type', 'status', 'stage', 'mode', 'old_name', 'new_name', 'old_mime', 'new_mime', 'error', 'created_at', 'updated_at' ) as $key ) {
			$operation->$key = (string) ( $row[ $key ] ?? '' );
		}

		$state            = json_decode( (string) ( $row['state'] ?? '' ), true );
		$operation->state = is_array( $state ) ? $state : array();

		return $operation;
	}

	/**
	 * Values for the database.
	 *
	 * @return array<string, int|string>
	 */
	public function to_row(): array {
		return array(
			'attachment_id' => $this->attachment_id,
			'user_id'       => $this->user_id,
			'type'          => $this->type,
			'status'        => $this->status,
			'stage'         => $this->stage,
			'mode'          => $this->mode,
			'version_id'    => $this->version_id,
			'source_id'     => $this->source_id,
			'old_name'      => mb_substr( $this->old_name, 0, 255 ),
			'new_name'      => mb_substr( $this->new_name, 0, 255 ),
			'old_mime'      => $this->old_mime,
			'new_mime'      => $this->new_mime,
			'old_size'      => $this->old_size,
			'new_size'      => $this->new_size,
			'links'         => $this->links,
			'state'         => (string) wp_json_encode( $this->state ),
			'error'         => $this->error,
			'created_at'    => $this->created_at,
			'updated_at'    => $this->updated_at,
		);
	}

	/**
	 * Whether the work is over.
	 */
	public function is_finished(): bool {
		return ! in_array( $this->status, array( self::STAGED, self::RUNNING ), true );
	}

	/**
	 * How much is done, in percent.
	 */
	public function progress(): int {
		if ( self::DONE === $this->status ) {
			return 100;
		}

		$start = array(
			'backup' => 0,
			'swap'   => 15,
			'sizes'  => 25,
			'links'  => 45,
			'finish' => 90,
			'cache'  => 95,
		);

		$percent = $start[ $this->stage ] ?? 0;

		if ( 'links' === $this->stage ) {
			$percent += (int) round( 45 * min( 1, max( 0, (float) ( $this->state['share'] ?? 0 ) ) ) );
		}

		return $percent;
	}
}
