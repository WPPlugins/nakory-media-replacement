/**
 * Builds elements. Texts are always set as text, never as HTML.
 *
 * @param {string}                tag      Tag, with classes after dots: "p.nkmr-note".
 * @param {Object}                props    Properties, "on…" listeners and attributes.
 * @param {...(Node|string|null)} children Content.
 * @return {HTMLElement} Element.
 */
export function el(tag, props = {}, ...children) {
  const [name, ...classes] = tag.split('.');
  const node = document.createElement(name);

  node.classList.add(...classes);

  Object.entries(props).forEach(([key, value]) => {
    if (key.startsWith('on')) {
      node.addEventListener(key.slice(2), value);
    } else if (key in node) {
      node[key] = value;
    } else {
      node.setAttribute(key, value);
    }
  });

  node.append(...children.filter((child) => child !== null && child !== undefined && child !== ''));

  return node;
}

/**
 * Progress bar with a text.
 *
 * @param {string} label What is going on.
 * @return {{node: HTMLElement, set: (percent: number, text?: string) => void}} Bar.
 */
export function progress(label) {
  const text = el('span', { textContent: label });
  const value = el('span.nkmr-progress__value', { textContent: '0%' });
  const fill = el('span.nkmr-progress__fill');
  const bar = el(
    'div.nkmr-progress__bar',
    {
      role: 'progressbar',
      'aria-label': label,
      'aria-valuemin': '0',
      'aria-valuemax': '100',
      'aria-valuenow': '0',
    },
    fill,
  );

  return {
    node: el(
      'div.nkmr-progress',
      {},
      el('p.nkmr-progress__text', { role: 'status' }, text, value),
      bar,
    ),
    set(percent, next) {
      const rounded = Math.max(0, Math.min(100, Math.round(percent)));

      value.textContent = `${rounded}%`;
      fill.style.width = `${rounded}%`;
      bar.setAttribute('aria-valuenow', String(rounded));

      if (next && next !== text.textContent) {
        text.textContent = next;
        bar.setAttribute('aria-label', next);
      }
    },
  };
}
