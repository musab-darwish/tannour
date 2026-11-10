import { existsSync } from 'node:fs';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { local } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

/*
 * Brand fonts — the single place to swap them.
 *
 * The font files live in resources/fonts, so they are bundled into the build
 * and served by the app itself (no CDN, works offline).
 * Each font gets a role alias; resources/css/app.css maps the roles to
 * Tailwind's `font-sans` / `font-display`, so swapping a font only touches
 * this file.
 *
 * Thmanyah Sans may not be redistributed, so its files are git-ignored
 * (see resources/fonts/thmanyah-sans/README.md). On a checkout without them
 * the build still works and the app uses the fallback stack from app.css.
 *
 * Every stack ends with fonts that contain the ₪ sign.
 */
const fontFallbacks = ['Noto Sans', 'Arial', 'sans-serif'];
const thmanyahSans = (weight) => `resources/fonts/thmanyah-sans/thmanyahsans-${weight}.woff2`;
const hasThmanyahSans = ['Regular', 'Medium', 'Bold', 'Black'].every((weight) => existsSync(thmanyahSans(weight)));

const brandFonts = hasThmanyahSans
    ? [
          // Interface text and numbers.
          local('Thmanyah Sans', {
              alias: 'ui',
              variants: [
                  { src: thmanyahSans('Regular'), weight: 400 },
                  { src: thmanyahSans('Medium'), weight: 500 },
                  { src: thmanyahSans('Bold'), weight: 700 },
              ],
              fallbacks: fontFallbacks,
              optimizedFallbacks: false,
              preload: [{ weight: 400 }],
          }),
          // Headings and the wordmark: the heavy cuts of the same family.
          local('Thmanyah Sans Heading', {
              alias: 'heading',
              variants: [
                  { src: thmanyahSans('Bold'), weight: 700 },
                  { src: thmanyahSans('Black'), weight: 900 },
              ],
              fallbacks: fontFallbacks,
              optimizedFallbacks: false,
              preload: [{ weight: 700 }],
          }),
      ]
    : [];

if (!hasThmanyahSans) {
    console.warn('[fonts] Thmanyah Sans files are missing — using system fonts. See resources/fonts/thmanyah-sans/README.md');
}

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            fonts: brandFonts,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
