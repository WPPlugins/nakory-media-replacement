<?php
/**
 * Texts of the replacement window.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Strings passed to the script.
 */
final class Strings {

	/**
	 * All texts.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		return array(
			'title'        => __( 'Replace file', 'nakory-media-replacement' ),
			'close'        => __( 'Close', 'nakory-media-replacement' ),
			'tabReplace'   => __( 'New file', 'nakory-media-replacement' ),
			'tabUsage'     => __( 'Where it is used', 'nakory-media-replacement' ),
			'tabHistory'   => __( 'History', 'nakory-media-replacement' ),
			'loading'      => __( 'Loading…', 'nakory-media-replacement' ),
			'drop'         => __( 'Drop the new file here', 'nakory-media-replacement' ),
			'choose'       => __( 'Choose a file', 'nakory-media-replacement' ),
			/* translators: 1: file extensions, 2: size, e.g. "20 MB". */
			'limits'       => __( 'Allowed: %1$s. Up to %2$s.', 'nakory-media-replacement' ),
			'noTypes'      => __( 'The plugin settings do not allow any files of this kind.', 'nakory-media-replacement' ),
			'tooLarge'     => __( 'The file is too large.', 'nakory-media-replacement' ),
			/* translators: %s: size, e.g. "20 MB". */
			'upTo'         => __( 'Up to %s.', 'nakory-media-replacement' ),
			'uploading'    => __( 'Uploading the file', 'nakory-media-replacement' ),
			'checking'     => __( 'Checking the file', 'nakory-media-replacement' ),
			'before'       => __( 'Now', 'nakory-media-replacement' ),
			'after'        => __( 'After the replacement', 'nakory-media-replacement' ),
			'confirm'      => __( 'Replace', 'nakory-media-replacement' ),
			'another'      => __( 'Choose another file', 'nakory-media-replacement' ),
			'sameUrl'      => __( 'The address of the file stays the same.', 'nakory-media-replacement' ),
			'newUrl'       => __( 'The file type changes, so the address gets a new extension. Links on the site are updated, the old address redirects to the new one.', 'nakory-media-replacement' ),
			'stage_backup' => __( 'Saving the old version', 'nakory-media-replacement' ),
			'stage_swap'   => __( 'Putting the file in place', 'nakory-media-replacement' ),
			'stage_sizes'  => __( 'Preparing image sizes', 'nakory-media-replacement' ),
			'stage_links'  => __( 'Updating links on the site', 'nakory-media-replacement' ),
			'stage_finish' => __( 'Removing the old files', 'nakory-media-replacement' ),
			'stage_cache'  => __( 'Clearing caches', 'nakory-media-replacement' ),
			'safeToClose'  => __( 'You can close this window: the work will go on in the background.', 'nakory-media-replacement' ),
			'doneReplace'  => __( 'The file is replaced', 'nakory-media-replacement' ),
			'doneRestore'  => __( 'The old version is back', 'nakory-media-replacement' ),
			/* translators: %s: number of places. */
			'linksUpdated' => __( 'Places with updated links: %s', 'nakory-media-replacement' ),
			/* translators: %s: number of places. */
			'linksSkipped' => __( 'Places where links could not be updated: %s. The old address redirects there.', 'nakory-media-replacement' ),
			'reloadEditor' => __( 'Reload the editor before you go on: it still holds the old address.', 'nakory-media-replacement' ),
			'openFile'     => __( 'Open the file', 'nakory-media-replacement' ),
			'undo'         => __( 'Roll back', 'nakory-media-replacement' ),
			'failed'       => __( 'The file was not replaced', 'nakory-media-replacement' ),
			'tryAgain'     => __( 'Try again', 'nakory-media-replacement' ),
			'noHistory'    => __( 'This file has not been replaced yet. Its old versions will appear here.', 'nakory-media-replacement' ),
			'restore'      => __( 'Bring back', 'nakory-media-replacement' ),
			'restoreAsk'   => __( 'Bring this version back? The current file will be kept in the history.', 'nakory-media-replacement' ),
			'cancel'       => __( 'Cancel', 'nakory-media-replacement' ),
			'searching'    => __( 'Searching the site', 'nakory-media-replacement' ),
			'notUsed'      => __( 'No places were found where this file is used.', 'nakory-media-replacement' ),
			/* translators: %s: number of places. */
			'usedIn'       => __( 'Places found: %s', 'nakory-media-replacement' ),
			'network'      => __( 'No connection to the server. Check the internet connection and try again.', 'nakory-media-replacement' ),
			'serverError'  => __( 'The server answered with an error. Try again.', 'nakory-media-replacement' ),
		);
	}
}
