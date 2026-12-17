<?php
/**
 * Buttons in the media library and in the media window of every editor.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Admin;

use Nakory\MediaReplacement\Core\Access;
use Nakory\MediaReplacement\Core\Assets;
use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Plugin;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Media screens. Gutenberg, the classic editor, ACF, Elementor, Divi and WPBakery all
 * open the same media window of WordPress, so one button there serves them all.
 */
final class MediaScreens implements Hookable {

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_filter( 'attachment_fields_to_edit', array( $this, 'window_field' ), 10, 2 );
		add_filter( 'media_row_actions', array( $this, 'row_action' ), 10, 2 );
		add_action( 'add_meta_boxes_attachment', array( $this, 'meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Button in the details of a file in the media window.
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @param WP_Post              $post   Attachment.
	 * @return array<string, mixed>
	 */
	public function window_field( $fields, $post ) {
		if ( $post instanceof WP_Post && Access::can_replace( $post->ID ) ) {
			$fields['nkmr_replace'] = array(
				'label'         => __( 'File', 'nakory-media-replacement' ),
				'input'         => 'html',
				'html'          => $this->button( $post->ID, 'button button-small' ),
				'show_in_edit'  => false,
				'show_in_modal' => true,
			);
		}

		return $fields;
	}

	/**
	 * Link in the list of the media library.
	 *
	 * @param array<string, string> $actions Actions.
	 * @param WP_Post               $post    Attachment.
	 * @return array<string, string>
	 */
	public function row_action( $actions, $post ) {
		if ( $post instanceof WP_Post && 'trash' !== $post->post_status && Access::can_replace( $post->ID ) ) {
			$actions['nkmr_replace'] = $this->button( $post->ID, 'button-link' );
		}

		return $actions;
	}

	/**
	 * Box on the edit screen of a file.
	 *
	 * @param WP_Post $post Attachment.
	 */
	public function meta_box( $post ): void {
		if ( Access::can_replace( $post->ID ) ) {
			add_meta_box( 'nkmr-replace', __( 'Replace file', 'nakory-media-replacement' ), array( $this, 'render_box' ), 'attachment', 'side', 'high' );
		}
	}

	/**
	 * Content of the box.
	 *
	 * @param WP_Post $post Attachment.
	 */
	public function render_box( $post ): void {
		echo '<p>' . esc_html__( 'Upload a new file in place of this one. Links keep working, the old version stays in the history.', 'nakory-media-replacement' ) . '</p>';
		echo $this->button( $post->ID, 'button button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in button().
	}

	/**
	 * Loads the window where there is no media window of WordPress.
	 *
	 * @param string $hook Screen.
	 */
	public function enqueue( $hook ): void {
		$screen = get_current_screen();

		if ( 'upload.php' === $hook || ( 'post.php' === $hook && $screen && 'attachment' === $screen->post_type ) ) {
			Plugin::instance()->get( Assets::class )->enqueue_replace();
		}
	}

	/**
	 * Button that opens the window.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $classes CSS classes.
	 */
	private function button( int $id, string $classes ): string {
		return sprintf( '<button type="button" class="%s" data-nkmr-replace="%d">%s</button>', esc_attr( $classes ), $id, esc_html__( 'Replace file', 'nakory-media-replacement' ) );
	}
}
