/**
 * Replacement window: new file, comparison, progress, usage and history.
 */
import { request, settings, t, upload } from './api.js';
import { el, progress } from './dom.js';
import { insideEditor, refreshScreen } from './refresh.js';

const RETRIES = 5;

const wait = (ms) =>
  new Promise((resolve) => {
    setTimeout(resolve, ms);
  });

const dimensions = (file) => (file.width && file.height ? `${file.width} × ${file.height}` : '');

// Rounded down, so the limit shown is never more than the real one: 2.5 MB, 512 KB.
const formatBytes = (bytes) =>
  bytes >= 1048576
    ? `${Math.floor((bytes / 1048576) * 10) / 10} MB`
    : `${Math.max(1, Math.floor(bytes / 1024))} KB`;

export class ReplaceWindow {
  /**
   * @param {number} id      Attachment ID.
   * @param {number} version Version to roll back to (0: none).
   */
  constructor(id, version = 0) {
    this.id = id;
    this.version = version;
    this.closed = false;
    this.staged = null;
    this.transfer = null;
    this.blob = '';
    this.usage = null;
    this.changed = false;
  }

  async open() {
    this.body = el('div.nkmr-window__body');
    this.tabs = el('div.nkmr-window__tabs', { role: 'tablist', hidden: true });
    this.name = el('p.nkmr-window__name');

    const title = el('h2.nkmr-window__title', { id: 'nkmr-window-title', textContent: t('title') });

    this.dialog = el(
      'dialog.nkmr-window',
      { 'aria-labelledby': 'nkmr-window-title' },
      el(
        'header.nkmr-window__head',
        {},
        el('div', {}, title, this.name),
        el('button.nkmr-window__close', {
          type: 'button',
          'aria-label': t('close'),
          textContent: '×',
          onclick: () => this.dialog.close(),
        }),
      ),
      this.tabs,
      this.body,
    );

    // The media window of WordPress must not take the file for a new upload.
    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach((type) =>
      this.dialog.addEventListener(type, (event) => {
        event.preventDefault();
        event.stopPropagation();
      }),
    );
    this.dialog.addEventListener('close', () => this.destroy());
    // Editors around the window listen to the keyboard as well.
    ['keydown', 'keyup', 'keypress'].forEach((type) =>
      this.dialog.addEventListener(type, (event) => event.stopPropagation()),
    );

    document.body.append(this.dialog);
    this.dialog.showModal();
    await this.load();
  }

  destroy() {
    this.closed = true;

    if (this.transfer) {
      this.transfer.abort();
    }

    this.discard();
    this.dialog.remove();

    // The log shows its rows as the server printed them.
    if (this.changed && document.querySelector('.nkmr-log')) {
      window.location.reload();
    }
  }

  /** Forgets an uploaded file that was not confirmed. */
  discard() {
    if (this.staged) {
      request(`operations/${this.staged.id}`, 'DELETE').catch(() => {});
      this.staged = null;
    }

    if (this.blob) {
      URL.revokeObjectURL(this.blob);
      this.blob = '';
    }
  }

  show(...nodes) {
    this.body.replaceChildren(...nodes.filter(Boolean));
  }

  notice(text, type = 'error') {
    return el(`p.nkmr-notice.nkmr-notice--${type}`, {
      role: type === 'error' ? 'alert' : 'note',
      textContent: text,
    });
  }

  async load() {
    this.show(el('p.nkmr-muted', { role: 'status', textContent: t('loading') }));

    try {
      this.info = await request(`attachments/${this.id}`);
    } catch (error) {
      this.show(this.notice(error.message));

      return;
    }

    if (this.closed) {
      return;
    }

    this.name.textContent = this.info.file.name;

    if (this.info.running) {
      this.run(this.info.running);

      return;
    }

    const version = this.info.versions.find((item) => item.id === this.version);

    if (version) {
      this.version = 0;
      this.askRestore(version);
    } else {
      this.renderTabs('replace');
    }
  }

  // ---- Tabs ------------------------------------------------------------------------

  renderTabs(current) {
    const tabs = {
      replace: [t('tabReplace'), () => this.renderReplace()],
      usage: [t('tabUsage'), () => this.renderUsage()],
      history: [`${t('tabHistory')} (${this.info.versions.length})`, () => this.renderHistory()],
    };
    const keys = Object.keys(tabs);

    this.body.id = 'nkmr-window-panel';
    this.body.setAttribute('role', 'tabpanel');
    this.body.setAttribute('aria-labelledby', `nkmr-tab-${current}`);
    this.tabs.hidden = false;
    this.tabs.replaceChildren(
      ...keys.map((key, index) =>
        el('button.nkmr-window__tab', {
          type: 'button',
          role: 'tab',
          id: `nkmr-tab-${key}`,
          tabIndex: key === current ? 0 : -1,
          'aria-selected': String(key === current),
          'aria-controls': 'nkmr-window-panel',
          textContent: tabs[key][0],
          onclick: () => this.renderTabs(key),
          onkeydown: (event) => {
            const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];

            if (step) {
              const next = keys[(index + step + keys.length) % keys.length];

              this.renderTabs(next);
              document.getElementById(`nkmr-tab-${next}`).focus();
            }
          },
        }),
      ),
    );
    this.tab = current;
    tabs[current][1]();
  }

  hideTabs() {
    this.tabs.hidden = true;
    this.body.removeAttribute('role');
    this.body.removeAttribute('aria-labelledby');
  }

  // ---- New file ----------------------------------------------------------------------

  renderReplace(error = '') {
    if (this.compared && this.staged) {
      this.renderComparison(this.compared);

      return;
    }

    const accept = settings.accept[this.info.file.family] || '';

    if (!accept) {
      this.show(this.card(this.info.file, t('before')), this.notice(t('noTypes')));

      return;
    }

    const input = el('input.nkmr-drop__input', {
      type: 'file',
      accept,
      id: 'nkmr-file',
      onchange: () => input.files[0] && this.take(input.files[0]),
    });
    const list = accept
      .split(',')
      .map((item) => item.slice(1).toUpperCase())
      .join(', ');
    const drop = el(
      'div.nkmr-drop',
      {},
      el('p.nkmr-drop__title', { textContent: t('drop') }),
      input,
      el('label.nkmr-button.nkmr-button--primary', {
        htmlFor: 'nkmr-file',
        textContent: t('choose'),
      }),
      el('p.nkmr-muted', { textContent: t('limits', list, formatBytes(settings.maxBytes)) }),
    );

    drop.addEventListener('dragover', () => drop.classList.add('is-over'));
    drop.addEventListener('dragleave', () => drop.classList.remove('is-over'));
    drop.addEventListener('drop', (event) => {
      drop.classList.remove('is-over');

      if (event.dataTransfer.files[0]) {
        this.take(event.dataTransfer.files[0]);
      }
    });

    this.show(
      error && this.notice(error),
      el('div.nkmr-compare', {}, this.card(this.info.file, t('before')), drop),
    );
  }

  async take(file) {
    if (file.size > settings.maxBytes) {
      this.renderReplace(`${t('tooLarge')} ${t('upTo', formatBytes(settings.maxBytes))}`);

      return;
    }

    const bar = progress(t('uploading'));

    this.hideTabs();
    this.show(bar.node);
    this.transfer = upload(`attachments/${this.id}/file`, file, (share) =>
      bar.set(share * 100, share >= 1 ? t('checking') : t('uploading')),
    );

    try {
      const answer = await this.transfer.promise;

      this.transfer = null;
      this.staged = answer.operation;
      this.compared = answer;

      // An SVG is cleaned on the server; as an image it cannot run anything here either.
      if (answer.old.family === 'image') {
        this.blob = URL.createObjectURL(file);
      }

      this.renderTabs('replace');
    } catch (error) {
      this.transfer = null;

      if (!error.aborted) {
        this.renderTabs('replace');
        this.renderReplace(error.message);
      }
    }
  }

  card(file, label, preview = file.preview) {
    return el(
      'figure.nkmr-card',
      {},
      el('figcaption.nkmr-card__label', { textContent: label }),
      el(
        'div.nkmr-card__view',
        {},
        preview
          ? el('img', { src: preview, alt: '' })
          : el('span.nkmr-card__type', { textContent: file.type }),
      ),
      el('p.nkmr-card__name', { textContent: file.name }),
      el('p.nkmr-muted', {
        textContent: [file.type, file.size, dimensions(file)].filter(Boolean).join(' · '),
      }),
    );
  }

  renderComparison({ old, new: fresh, warnings, operation }) {
    const button = el('button.nkmr-button.nkmr-button--primary', {
      type: 'button',
      textContent: t('confirm'),
      onclick: () => {
        button.disabled = true;
        this.launch(`operations/${operation.id}/start`);
      },
    });

    this.show(
      el(
        'div.nkmr-compare',
        {},
        this.card(old, t('before')),
        this.card(fresh, t('after'), this.blob),
      ),
      this.notice(t(operation.mode === 'rename' ? 'newUrl' : 'sameUrl'), 'info'),
      ...warnings.map((text) => this.notice(text, 'warning')),
      el(
        'div.nkmr-actions',
        {},
        button,
        el('button.nkmr-button', {
          type: 'button',
          textContent: t('another'),
          onclick: () => {
            this.discard();
            this.compared = null;
            this.renderReplace();
          },
        }),
      ),
    );
    button.focus();
  }

  // ---- Progress ------------------------------------------------------------------------

  async launch(path) {
    // At once: a second click must not start a second operation.
    this.hideTabs();
    this.show(progress(t('stage_backup')).node);

    try {
      const { operation } = await request(path, 'POST');

      this.staged = null;
      this.compared = null;
      await this.run(operation);
    } catch (error) {
      this.failed(error.message);
    }
  }

  async run(first) {
    const bar = progress(t('stage_backup'));
    let operation = first;
    let errors = 0;

    this.hideTabs();
    this.show(bar.node, el('p.nkmr-muted', { textContent: t('safeToClose') }));

    while (operation.status === 'running') {
      bar.set(operation.progress, operation.stage ? t(`stage_${operation.stage}`) : '');

      if (this.closed) {
        // The scheduler of WordPress takes over.
        return;
      }

      const before = `${operation.stage}-${operation.progress}`;

      try {
        ({ operation } = await request(`operations/${operation.id}/run`, 'POST'));
        errors = 0;
      } catch (error) {
        errors += 1;

        if (!error.retry || errors > RETRIES) {
          this.failed(error.message);

          return;
        }

        await wait(1500 * errors);
        continue;
      }

      // Nothing moved: another tab or the scheduler is working on it.
      if (before === `${operation.stage}-${operation.progress}`) {
        await wait(700);
      }
    }

    this.changed = true;

    if (operation.status !== 'done') {
      this.failed(operation.error);

      return;
    }

    bar.set(100);
    await refreshScreen(operation);

    if (!this.closed) {
      this.finished(operation);
    }
  }

  failed(text) {
    this.hideTabs();
    this.show(
      el('p.nkmr-result.nkmr-result--failed', { textContent: t('failed') }),
      this.notice(text || t('serverError')),
      el(
        'div.nkmr-actions',
        {},
        el('button.nkmr-button', {
          type: 'button',
          textContent: t('tryAgain'),
          onclick: () => {
            this.discard();
            this.compared = null;
            this.load();
          },
        }),
      ),
    );
  }

  finished(operation) {
    const close = el('button.nkmr-button.nkmr-button--primary', {
      type: 'button',
      textContent: t('close'),
      onclick: () => this.dialog.close(),
    });

    this.name.textContent = decodeURIComponent(operation.url.split('?')[0].split('/').pop());
    this.discard();
    this.show(
      el('p.nkmr-result', {
        role: 'status',
        textContent: t(operation.type === 'restore' ? 'doneRestore' : 'doneReplace'),
      }),
      operation.links
        ? el('p.nkmr-muted', { textContent: t('linksUpdated', operation.links) })
        : null,
      operation.skipped ? this.notice(t('linksSkipped', operation.skipped), 'warning') : null,
      operation.error ? this.notice(operation.error, 'warning') : null,
      operation.mode === 'rename' && insideEditor()
        ? this.notice(t('reloadEditor'), 'warning')
        : null,
      el(
        'div.nkmr-actions',
        {},
        close,
        el('a.nkmr-button', {
          href: operation.url,
          target: '_blank',
          rel: 'noopener',
          textContent: t('openFile'),
        }),
        el('button.nkmr-button', {
          type: 'button',
          textContent: t('undo'),
          onclick: () => this.launch(`versions/${operation.version}/restore`),
        }),
      ),
    );
    close.focus();
  }

  // ---- Usage ---------------------------------------------------------------------------

  async renderUsage() {
    if (this.usage) {
      this.drawUsage();

      return;
    }

    const bar = progress(t('searching'));
    const found = new Map();
    let cursor = {};

    this.show(bar.node);

    try {
      for (;;) {
        const answer = await request(`attachments/${this.id}/usage`, 'POST', { cursor });

        answer.items.forEach((item) => found.set(item.key, item));
        bar.set(answer.share * 100);
        cursor = answer.cursor;

        if (this.closed || this.tab !== 'usage' || !bar.node.isConnected) {
          return;
        }

        if (answer.done) {
          break;
        }
      }

      this.usage = [...found.values()];
      this.drawUsage();
    } catch (error) {
      if (bar.node.isConnected) {
        this.show(this.notice(error.message));
      }
    }
  }

  drawUsage() {
    if (!this.usage.length) {
      this.show(el('p.nkmr-muted', { textContent: t('notUsed') }));

      return;
    }

    this.show(
      el('p.nkmr-muted', { textContent: t('usedIn', this.usage.length) }),
      el(
        'ul.nkmr-list',
        {},
        ...this.usage.map((item) =>
          el(
            'li.nkmr-list__item',
            {},
            item.url
              ? el('a', {
                  href: item.url,
                  target: '_blank',
                  rel: 'noopener',
                  textContent: item.title || item.key,
                })
              : el('span', { textContent: item.title || item.key }),
            el('span.nkmr-muted', { textContent: item.kind }),
          ),
        ),
      ),
    );
  }

  // ---- History --------------------------------------------------------------------------

  describe(version) {
    return [version.date, version.size, dimensions(version)].filter(Boolean).join(' · ');
  }

  renderHistory() {
    if (!this.info.versions.length) {
      this.show(el('p.nkmr-muted', { textContent: t('noHistory') }));

      return;
    }

    this.show(
      el(
        'ul.nkmr-list',
        {},
        ...this.info.versions.map((version) =>
          el(
            'li.nkmr-list__item',
            {},
            el(
              'div',
              {},
              el('strong', { textContent: version.name }),
              el('p.nkmr-muted', { textContent: this.describe(version) }),
            ),
            el('button.nkmr-button', {
              type: 'button',
              textContent: t('restore'),
              onclick: () => this.askRestore(version),
            }),
          ),
        ),
      ),
    );
  }

  askRestore(version) {
    const button = el('button.nkmr-button.nkmr-button--primary', {
      type: 'button',
      textContent: t('restore'),
      onclick: () => {
        button.disabled = true;
        this.discard();
        this.launch(`versions/${version.id}/restore`);
      },
    });

    this.hideTabs();
    this.show(
      el('p', { textContent: t('restoreAsk') }),
      el('p', {}, el('strong', { textContent: version.name })),
      el('p.nkmr-muted', { textContent: this.describe(version) }),
      el(
        'div.nkmr-actions',
        {},
        button,
        el('button.nkmr-button', {
          type: 'button',
          textContent: t('cancel'),
          onclick: () => this.renderTabs('history'),
        }),
      ),
    );
    button.focus();
  }
}
