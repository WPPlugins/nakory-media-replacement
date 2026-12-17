import { resolve } from 'node:path';

/**
 * Bundles, built as classic IIFE scripts with a stylesheet each (assets/dist/<name>.js and
 * .css). Classic, because the replacement window also opens inside page builders that do
 * not print ES modules. Run by scripts/build.js, one build per entry.
 */
export const entries = {
  // Replacement window: media library, media window of every editor, log.
  replace: 'assets/src/js/replace.js',
  // Version marks in the media library and the media window.
  media: 'assets/src/js/media.js',
  // Settings and log screens.
  admin: 'assets/src/js/admin.js',
};

/**
 * Vite config of one bundle.
 *
 * @param {string}  name  Entry.
 * @param {boolean} dev   Source maps, no minification.
 * @param {boolean} watch Build again after every change.
 * @return {import('vite').InlineConfig} Config.
 */
export const config = (name, dev, watch) => ({
  configFile: false,
  root: import.meta.dirname,
  mode: dev ? 'development' : 'production',
  publicDir: false,
  logLevel: 'warn',
  build: {
    outDir: 'assets/dist',
    emptyOutDir: false,
    target: 'es2022',
    sourcemap: dev,
    minify: !dev,
    watch: watch ? {} : null,
    lib: {
      entry: resolve(import.meta.dirname, entries[name]),
      formats: ['iife'],
      name: `nkmr_${name}`,
      fileName: () => `${name}.js`,
      cssFileName: name,
    },
  },
});
