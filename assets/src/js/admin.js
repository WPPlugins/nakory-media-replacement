/**
 * Settings screen: tells when there are unsaved changes and marks the section being read.
 */
import '../scss/admin.scss';

const cfg = window.nkmrAdmin || {};
const form = document.querySelector('[data-nkmr-form]');
const state = document.querySelector('[data-nkmr-save-state]');

if (form && state) {
  let dirty = false;

  form.addEventListener('input', () => {
    dirty = true;
    state.textContent = cfg.unsaved || '';
    state.classList.add('is-dirty');
  });

  form.addEventListener('submit', () => {
    dirty = false;
  });

  window.addEventListener('beforeunload', (event) => {
    if (dirty) {
      event.preventDefault();
    }
  });
}

const links = [...document.querySelectorAll('[data-nkmr-index] a')];
const sections = links.map((link) => document.getElementById(link.hash.slice(1))).filter(Boolean);

if (sections.length > 1) {
  const visible = new Set();
  const observer = new IntersectionObserver(
    (entries) => {
      entries.forEach((entry) => visible[entry.isIntersecting ? 'add' : 'delete'](entry.target));

      const current = sections.find((section) => visible.has(section));

      links.forEach((link) =>
        link.classList.toggle('is-current', Boolean(current) && link.hash === `#${current.id}`),
      );
    },
    { rootMargin: '-60px 0px -55% 0px' },
  );

  sections.forEach((section) => observer.observe(section));
}
