# Thmanyah Sans

The interface uses **Thmanyah Sans** (خط ثمانية). Its license allows using and
embedding the font in websites and applications, but **forbids redistributing
the font files** (uploading or hosting them anywhere for download). For that
reason the files are git-ignored and are not part of this repository.

## Setup

1. Download the family from the official site: <https://font.thmanyah.com>
2. Copy these four files from `thmanyahsans/woff2/` into this folder:
   - `thmanyahsans-Regular.woff2`
   - `thmanyahsans-Medium.woff2`
   - `thmanyahsans-Bold.woff2`
   - `thmanyahsans-Black.woff2`
3. Run `npm run build` (or `npm run dev`).

Without the files the app still builds and runs; it falls back to the system
fonts listed in `vite.config.js`.
