<?php
/**
 * Table of the replacement log.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Admin;

use Nakory\MediaReplacement\Core\Access;
use Nakory\MediaReplacement\Replace\Operation;
use Nakory\MediaReplacement\Replace\OperationRepository;
use Nakory\MediaReplacement\Storage\VersionRepository;
use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filters of a list, nothing is changed.

/**
 * Log table. Users who may not edit files of others see their own replacements only.
 */
final class LogTable extends WP_List_Table {

	private const PER_PAGE = 20;

	/**
	 * Saved versions that still exist, of the rows on this page.
	 *
	 * @var int[]
	 */
	private array $saved = array();

	/**
	 * Constructor.
	 *
	 * @param OperationRepository $operations Operations.
	 * @param VersionRepository   $versions   Old versions.
	 */
	public function __construct(
		private readonly OperationRepository $operations,
		private readonly VersionRepository $versions,
	) {
		parent::__construct(
			array(
				'singular' => 'replacement',
				'plural'   => 'replacements',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'file'   => __( 'File', 'nakory-media-replacement' ),
			'change' => __( 'What changed', 'nakory-media-replacement' ),
			'user'   => __( 'Who', 'nakory-media-replacement' ),
			'date'   => __( 'When', 'nakory-media-replacement' ),
			'status' => __( 'Result', 'nakory-media-replacement' ),
			'action' => __( 'Rollback', 'nakory-media-replacement' ),
		);
	}

	/**
	 * Reads the rows.
	 */
	public function prepare_items(): void {
		$filters = array(
			'search' => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
			'type'   => $this->choice( 'nkmr_type', array( Operation::REPLACE, Operation::RESTORE ) ),
			'status' => $this->choice( 'nkmr_status', array( Operation::DONE, Operation::FAILED, Operation::RUNNING ) ),
			'user'   => $this->sees_all() ? absint( $_REQUEST['nkmr_user'] ?? 0 ) : get_current_user_id(),
		);
		$result  = $this->operations->query( $filters, $this->get_pagenum(), self::PER_PAGE );

		$this->items = $result['items'];
		$this->saved = $this->versions->existing( array_filter( array_map( static fn( Operation $operation ): int => $operation->version_id, $result['items'] ) ) );

		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => self::PER_PAGE,
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), array(), 'file' );
	}

	/**
	 * Text of an empty table.
	 */
	public function no_items(): void {
		esc_html_e( 'No replacements found. Open the media library and choose “Replace file” next to any file.', 'nakory-media-replacement' );
	}

	/**
	 * Filters above the table.
	 *
	 * @param string $which "top" or "bottom".
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		echo '<div class="alignleft actions">';

		$this->select(
			'nkmr_type',
			__( 'All actions', 'nakory-media-replacement' ),
			array(
				Operation::REPLACE => __( 'Replacements', 'nakory-media-replacement' ),
				Operation::RESTORE => __( 'Rollbacks', 'nakory-media-replacement' ),
			)
		);

		$this->select(
			'nkmr_status',
			__( 'All results', 'nakory-media-replacement' ),
			array(
				Operation::DONE    => __( 'Done', 'nakory-media-replacement' ),
				Operation::FAILED  => __( 'Failed', 'nakory-media-replacement' ),
				Operation::RUNNING => __( 'In progress', 'nakory-media-replacement' ),
			)
		);

		if ( $this->sees_all() ) {
			$users = array();

			foreach ( $this->operations->users() as $id ) {
				$users[ $id ] = $this->user_name( $id );
			}

			$this->select( 'nkmr_user', __( 'All users', 'nakory-media-replacement' ), $users );
		}

		submit_button( __( 'Filter', 'nakory-media-replacement' ), '', 'nkmr_filter', false );
		echo '</div>';
	}

	/**
	 * Column: file.
	 *
	 * @param Operation $item Row.
	 */
	protected function column_file( $item ): string {
		$post = get_post( $item->attachment_id );
		$name = Operation::DONE === $item->status ? $item->new_name : $item->old_name;
		$link = $post ? get_edit_post_link( $post ) : '';
		$icon = $post ? wp_get_attachment_image( $post->ID, array( 48, 48 ), true, array( 'class' => 'nkmr-log__thumb' ) ) : '';

		return '<div class="nkmr-log__file">' . $icon . ( $link ? '<a href="' . esc_url( $link ) . '"><strong>' . esc_html( $name ) . '</strong></a>' : '<strong>' . esc_html( $name ) . '</strong>' ) . '</div>';
	}

	/**
	 * Column: what changed.
	 *
	 * @param Operation $item Row.
	 */
	protected function column_change( $item ): string {
		$type = Operation::RESTORE === $item->type ? __( 'Rollback', 'nakory-media-replacement' ) : __( 'Replacement', 'nakory-media-replacement' );
		$line = $item->old_name === $item->new_name ? size_format( $item->old_size, 1 ) . ' → ' . size_format( $item->new_size, 1 ) : $item->old_name . ' → ' . $item->new_name;
		$html = '<strong>' . esc_html( $type ) . '</strong><br>' . esc_html( $line );

		if ( $item->links > 0 ) {
			/* translators: %s: number of places. */
			$html .= '<br><span class="nkmr-log__note">' . esc_html( sprintf( __( 'Places with updated links: %s', 'nakory-media-replacement' ), number_format_i18n( $item->links ) ) ) . '</span>';
		}

		return $html;
	}

	/**
	 * Column: who.
	 *
	 * @param Operation $item Row.
	 */
	protected function column_user( $item ): string {
		return esc_html( $this->user_name( $item->user_id ) );
	}

	/**
	 * Column: when.
	 *
	 * @param Operation $item Row.
	 */
	protected function column_date( $item ): string {
		return esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $item->created_at . ' UTC' ) ) );
	}

	/**
	 * Column: result.
	 *
	 * @param Operation $item Row.
	 */
	protected function column_status( $item ): string {
		$labels = array(
			Operation::DONE    => __( 'Done', 'nakory-media-replacement' ),
			Operation::FAILED  => __( 'Failed', 'nakory-media-replacement' ),
			Operation::RUNNING => __( 'In progress', 'nakory-media-replacement' ),
		);

		return sprintf( '<span class="nkmr-status nkmr-status--%s">%s</span>', esc_attr( $item->status ), esc_html( $labels[ $item->status ] ?? $item->status ) )
			. ( '' !== $item->error ? '<br><span class="nkmr-log__note">' . esc_html( $item->error ) . '</span>' : '' );
	}

	/**
	 * Column: rollback.
	 *
	 * @param Operation $item Row.
	 */
	protected function column_action( $item ): string {
		if ( Operation::DONE !== $item->status || ! Access::can_replace( $item->attachment_id ) ) {
			return '';
		}

		if ( ! in_array( $item->version_id, $this->saved, true ) ) {
			return '<span class="nkmr-log__note">' . esc_html__( 'The old version is no longer stored', 'nakory-media-replacement' ) . '</span>';
		}

		return sprintf( '<button type="button" class="button" data-nkmr-replace="%d" data-nkmr-version="%d">%s</button>', $item->attachment_id, $item->version_id, esc_html__( 'Roll back', 'nakory-media-replacement' ) );
	}

	/**
	 * Whether the user sees the replacements of others.
	 */
	private function sees_all(): bool {
		return current_user_can( 'edit_others_posts' );
	}

	/**
	 * Name of a user.
	 *
	 * @param int $id User ID.
	 */
	private function user_name( int $id ): string {
		$user = $id > 0 ? get_userdata( $id ) : false;

		return match ( true ) {
			false !== $user => $user->display_name,
			$id > 0         => __( 'Deleted user', 'nakory-media-replacement' ),
			default         => 'WP-CLI',
		};
	}

	/**
	 * Submitted value of a filter.
	 *
	 * @param string   $name    Field.
	 * @param string[] $allowed Possible values.
	 */
	private function choice( string $name, array $allowed ): string {
		$value = isset( $_REQUEST[ $name ] ) ? sanitize_key( wp_unslash( $_REQUEST[ $name ] ) ) : '';

		return in_array( $value, $allowed, true ) ? $value : '';
	}

	/**
	 * Prints a filter.
	 *
	 * @param string                    $name    Field.
	 * @param string                    $all     Text of "no filter".
	 * @param array<int|string, string> $options Value => text.
	 */
	private function select( string $name, string $all, array $options ): void {
		$current = isset( $_REQUEST[ $name ] ) ? sanitize_key( wp_unslash( $_REQUEST[ $name ] ) ) : '';

		printf( '<select name="%s" aria-label="%s"><option value="">%s</option>', esc_attr( $name ), esc_attr( $all ), esc_html( $all ) );

		foreach ( $options as $value => $text ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $value ), selected( $current, (string) $value, false ), esc_html( $text ) );
		}

		echo '</select>';
	}
}
