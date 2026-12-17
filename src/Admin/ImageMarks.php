<?php
/**
 * Version marks of replaced images on the screens of the dashboard.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Admin;

use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Frontend\Stamps;
use Nakory\MediaReplacement\Media\FileIndex;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * The browser may keep the old copy of a file whose address did not change. The mark is
 * added only where an image is shown: addresses that can be copied or inserted into
 * content stay clean.
 */
final class ImageMarks implements Hookable {

	/** Screens that only show images. */
	private const SCREENS = array( 'upload', 'attachment', 'media_page_' . LogPage::SLUG );

	/**
	 * Constructor.
	 *
	 * @param FileIndex $index  File names.
	 * @param Stamps    $stamps Version marks.
	 */
	public function __construct(
		private readonly FileIndex $index,
		private readonly Stamps $stamps,
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		// Media library (grid) and media window: assets/src/js/media.js adds the mark.
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'window' ), 10, 2 );
		// The files of a whole page of the grid are looked up at once.
		add_action( 'wp_ajax_query-attachments', array( $this, 'listen_query' ), 0 );
		// Media library (list), edit screen of a file, log.
		add_action( 'current_screen', array( $this, 'listen' ) );
	}

	/**
	 * Gives the mark to the media window.
	 *
	 * @param array<string, mixed>|mixed $data Data of the attachment.
	 * @param WP_Post|mixed              $post Attachment.
	 * @return array<string, mixed>|mixed
	 */
	public function window( $data, $post ) {
		if ( is_array( $data ) && $post instanceof WP_Post && FileIndex::has_files() ) {
			$path = (string) get_post_meta( $post->ID, '_wp_attached_file', true );
			$row  = $this->index->lookup( array( $path ) )[ $path ] ?? null;

			if ( $row ) {
				$data['nkmrVer'] = $row['stamp'];
			}
		}

		return $data;
	}

	/**
	 * Marks images on the screens that only show them.
	 *
	 * @param \WP_Screen $screen Screen.
	 */
	public function listen( $screen ): void {
		if ( in_array( $screen->id, self::SCREENS, true ) && FileIndex::has_files() ) {
			add_filter( 'the_posts', array( $this, 'prefetch' ) );
			add_filter( 'wp_get_attachment_image_src', array( $this, 'image' ) );
			add_filter( 'wp_calculate_image_srcset', array( $this, 'srcset' ) );
		}
	}

	/**
	 * Looks up the files of the media grid when it asks for a page of attachments.
	 */
	public function listen_query(): void {
		if ( FileIndex::has_files() ) {
			add_filter( 'the_posts', array( $this, 'prefetch' ) );
		}
	}

	/**
	 * Looks up the files of all listed attachments with one query, instead of one query
	 * per image and per size.
	 *
	 * @param mixed $posts Found posts.
	 * @return mixed
	 */
	public function prefetch( $posts ) {
		$ids = array();

		foreach ( is_array( $posts ) ? $posts : array() as $post ) {
			if ( $post instanceof WP_Post && 'attachment' === $post->post_type ) {
				$ids[] = $post->ID;
			}
		}

		if ( ! $ids ) {
			return $posts;
		}

		// One query for all; WordPress then skips what is already cached.
		update_meta_cache( 'post', $ids );
		$paths = array();

		foreach ( $ids as $id ) {
			$file = (string) get_post_meta( $id, '_wp_attached_file', true );

			if ( '' === $file ) {
				continue;
			}

			$dir     = dirname( $file );
			$dir     = '.' === $dir ? '' : $dir . '/';
			$meta    = wp_get_attachment_metadata( $id, true );
			$names   = is_array( $meta ) ? array_column( array_filter( (array) ( $meta['sizes'] ?? array() ), 'is_array' ), 'file' ) : array();
			$names[] = is_array( $meta ) ? ( $meta['original_image'] ?? '' ) : '';
			$paths[] = $file;

			foreach ( array_filter( $names, 'is_string' ) as $name ) {
				if ( '' !== $name ) {
					$paths[] = $dir . wp_basename( $name );
				}
			}
		}

		$this->index->lookup( $paths );

		return $posts;
	}

	/**
	 * Marks an image.
	 *
	 * @param array<int, mixed>|false $image Address, width, height.
	 * @return array<int, mixed>|false
	 */
	public function image( $image ) {
		if ( is_array( $image ) && is_string( $image[0] ?? null ) ) {
			$image[0] = $this->stamps->stamp( $image[0] );
		}

		return $image;
	}

	/**
	 * Marks the other sizes of an image.
	 *
	 * @param array<int, array<string, mixed>>|mixed $sources Sizes.
	 * @return array<int, array<string, mixed>>|mixed
	 */
	public function srcset( $sources ) {
		if ( is_array( $sources ) ) {
			foreach ( $sources as $width => $source ) {
				$sources[ $width ]['url'] = $this->stamps->stamp( (string) $source['url'] );
			}
		}

		return $sources;
	}
}
