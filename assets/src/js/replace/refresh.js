/**
 * Shows the new file on the current screen without a reload.
 */

/**
 * Path of a URL without the query.
 *
 * @param {string} url URL.
 * @return {string} Origin and path.
 */
const bare = (url) => {
  try {
    const { origin, pathname } = new URL(url, window.location.href);

    return origin + pathname;
  } catch {
    return '';
  }
};

/**
 * Loads files past the browser cache, then draws their images again.
 *
 * @param {Object} operation Finished operation.
 * @return {Promise<void>} Resolves when the screen is up to date.
 */
export async function refreshScreen(operation) {
  // "reload" also replaces the copy in the cache, so the plain address is fresh again.
  await Promise.allSettled(
    operation.files.map((url) => fetch(url, { cache: 'reload', credentials: 'same-origin' })),
  );

  const changed = new Set(operation.files.map(bare));

  document.querySelectorAll('img').forEach((image) => {
    if (changed.has(bare(image.currentSrc || image.src))) {
      const url = new URL(image.src, window.location.href);

      url.searchParams.set('nkmr', String(operation.id));
      image.removeAttribute('srcset');
      image.src = url.href;
    }
  });

  // The media window keeps its own copy of the data: address, size, dimensions.
  const media = window.wp && window.wp.media;

  if (media && media.attachment) {
    const model = media.attachment(operation.attachment);

    if (model && model.fetch) {
      await Promise.resolve(model.fetch()).catch(() => {});
    }
  }
}

/**
 * Whether a page with unsaved content is open around the window.
 *
 * @return {boolean} True in the block, classic, Elementor and other editors.
 */
export const insideEditor = () =>
  Boolean(
    document.querySelector(
      '.block-editor, #wp-content-wrap, body.elementor-editor-active, #et-fb-app, body.vc_editor',
    ),
  );
