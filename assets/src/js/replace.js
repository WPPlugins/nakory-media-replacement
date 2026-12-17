/**
 * Opens the replacement window from any button with data-nkmr-replace: in the media
 * library, on the edit screen of a file, in the log and in the media window of editors.
 */
import '../scss/replace.scss';
import { ReplaceWindow } from './replace/window.js';

// Capturing: the media window stops clicks inside it.
document.addEventListener(
  'click',
  (event) => {
    const button = event.target instanceof Element && event.target.closest('[data-nkmr-replace]');

    if (!button || document.querySelector('dialog.nkmr-window')) {
      return;
    }

    event.preventDefault();
    event.stopPropagation();

    new ReplaceWindow(
      Number(button.dataset.nkmrReplace),
      Number(button.dataset.nkmrVersion || 0),
    ).open();
  },
  true,
);
