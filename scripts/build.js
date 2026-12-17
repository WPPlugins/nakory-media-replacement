/**
 * Builds all bundles into assets/dist.
 *
 *   node scripts/build.js                production build
 *   node scripts/build.js --dev          source maps, no minification
 *   node scripts/build.js --dev --watch  builds again after every change
 */
import { rmSync } from 'node:fs';
import { resolve } from 'node:path';
import { build } from 'vite';
import { config, entries } from '../vite.config.js';

const dev = process.argv.includes('--dev');
const watch = process.argv.includes('--watch');

rmSync(resolve(import.meta.dirname, '../assets/dist'), { recursive: true, force: true });

for (const name of Object.keys(entries)) {
  await build(config(name, dev, watch));
  process.stdout.write(`✔ ${name}\n`);
}
