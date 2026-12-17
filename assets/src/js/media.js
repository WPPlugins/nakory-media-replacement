/**
 * Media library and media window: shows replaced images with their version mark, so the
 * browser does not take the old copy from its cache. The data of the files is not changed:
 * addresses that are copied or inserted into content stay clean.
 */
const view = window.wp?.media?.view?.Attachment;

if (view) {
  const { render } = view.prototype;

  view.prototype.render = function (...args) {
    const result = render.apply(this, args);

    // The details do not draw themselves again when the data changes.
    if (!this.nkmrListens && this.options.rerenderOnModelChange === false) {
      this.nkmrListens = true;
      this.listenTo(this.model, 'change:nkmrVer', this.render);
    }

    const version = this.model.get('nkmrVer');

    if (version) {
      this.el.querySelectorAll('img').forEach((image) => {
        const src = image.getAttribute('src');

        if (src && !src.includes('?') && src !== this.model.get('icon')) {
          image.src = `${src}?ver=${version}`;
        }
      });
    }

    return result;
  };
}
