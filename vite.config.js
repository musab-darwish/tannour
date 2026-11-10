import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { fontsource } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

/*
 * Brand fonts — the single place to swap them.
 *
 * Files come from the @fontsource npm packages, so they are bundled into the
 * build and served by the app itself (no CDN, works offline).
 * Each font gets a role alias; resources/css/app.css maps the roles to
 * Tailwind's `font-sans` / `font-display`, so swapping a font is a change
 * to the family name here plus `npm install @fontsource/<new-font>`.
 *
 * Every stack ends with fonts that contain the ₪ sign.
 */
const fontFallbacks = ['Noto Sans', 'Arial', 'sans-serif'];
const fontSubsets = ['arabic', 'latin', 'latin-ext'];

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            fonts: [
                // Interface text and numbers.
                fontsource('Readex Pro', {
                    alias: 'ui',
                    weights: [400, 500, 600],
                    subsets: fontSubsets,
                    fallbacks: fontFallbacks,
                    preload: [{ weight: 400 }],
                }),
                // Headings and the wordmark.
                fontsource('Baloo Bhaijaan 2', {
                    alias: 'heading',
                    weights: [600, 700],
                    subsets: fontSubsets,
                    fallbacks: fontFallbacks,
                    preload: [{ weight: 700 }],
                }),
            ],
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
