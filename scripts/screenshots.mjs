// Retakes the screenshots in docs/screenshots from a running copy of the demo.
//
//   1. php artisan demo:reset          with DEMO_MODE=true in .env, as the README sets it up
//   2. php artisan serve               with DEMO_MODE=false in .env: no demo banner in the shots
//   3. npm run screenshots             or only some: npm run screenshots -- home sell
//   4. DEMO_MODE=true in .env again
//
// In the daytime, so a cashier has a shift open for the selling screen.
// It refuses to run without the Thmanyah Sans files (resources/fonts), so a
// screenshot is never taken in a fallback font. It drives the Chrome
// installed on the machine; CHROME_PATH points it at another Chromium, and
// APP_URL at another address (default http://127.0.0.1:8000).

import { chromium } from 'playwright-core';
import { fileURLToPath } from 'node:url';

const base = (process.env.APP_URL ?? 'http://127.0.0.1:8000').replace(/\/$/, '');
const out = (name) => fileURLToPath(new URL(`../docs/screenshots/${name}.png`, import.meta.url));
const wanted = process.argv.slice(2);

// The demo's accounts, all with the demo seeder's password.
const PASSWORD = 'password';
const OWNER = 'owner';
// The morning and the evening cashier: the selling screen is shot as whichever has a shift open now.
const CASHIERS = ['cashier', 'cashier2'];

const desk = { viewport: { width: 1280, height: 860 }, deviceScaleFactor: 2 };
const phone = { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true };

// The bakery's working day, as the app counts it: in Gaza, from 04:00 to 04:00.
const gazaDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Gaza', year: 'numeric', month: '2-digit', day: '2-digit' });
const daysAgo = (days) => gazaDate.format(new Date(Date.now() - 4 * 3_600_000 - days * 86_400_000));

/** A box around one or more elements, with room around them, on the whole page (shot with fullPage). */
async function around(page, locators, margin = 16) {
    const scroll = await page.evaluate(() => ({ x: window.scrollX, y: window.scrollY }));
    const boxes = (await Promise.all(locators.map((locator) => locator.boundingBox())))
        .map((box) => ({ ...box, x: box.x + scroll.x, y: box.y + scroll.y }));
    const left = Math.min(...boxes.map((box) => box.x)) - margin;
    const top = Math.min(...boxes.map((box) => box.y)) - margin;
    const right = Math.max(...boxes.map((box) => box.x + box.width)) + margin;
    const bottom = Math.max(...boxes.map((box) => box.y + box.height)) + margin;

    return { x: Math.max(0, left), y: Math.max(0, top), width: right - left, height: bottom - top };
}

/** Signs in through the form, as a person would. */
async function signIn(page, username) {
    await page.goto(`${base}/login`);
    // Typed before Livewire starts, the form would be sent by the browser itself.
    await page.waitForFunction(() => document.querySelector('[wire\\:id]')?.__livewire !== undefined);
    await page.fill('#username', username);
    await page.fill('#password', PASSWORD);
    await page.getByRole('button', { name: 'دخول' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

// Each shot: who signs in, on what screen, and what it does before the picture.
const shots = {
    sell: { as: CASHIERS, device: desk, go: '/sell', before: (page) => page.getByRole('button', { name: /^2\s*كغ$/ }).click() },
    'sell-phone': { as: CASHIERS, device: phone, go: '/sell', before: (page) => page.getByRole('button', { name: /^2\s*كغ$/ }).click() },
    home: { as: OWNER, device: desk, go: '/' },
    'home-phone': { as: OWNER, device: phone, go: '/' },
    charts: {
        as: OWNER,
        device: desk,
        go: '/',
        clip: (page) => around(page, [
            page.locator('section[aria-labelledby="sales-chart-title"]'),
            page.locator('section[aria-labelledby="cost-chart-title"]'),
        ]),
    },
    flour: { as: OWNER, device: desk, go: '/', clip: (page) => around(page, [page.locator('section[aria-labelledby="held-title"]')]) },
    production: { as: OWNER, device: desk, go: '/production/day' },
    orders: { as: OWNER, device: desk, go: '/orders' },
    'bread-count': { as: OWNER, device: desk, go: '/product-counts' },
    statement: {
        as: OWNER,
        device: desk,
        go: async (page) => {
            await page.goto(`${base}/customers?q=${encodeURIComponent('مركز إيواء الأمل')}`);
            const href = await page.getByRole('link', { name: 'كشف' }).first().getAttribute('href');

            return `${href}?from=${daysAgo(14)}&to=${daysAgo(0)}`;
        },
    },
    cost: {
        as: OWNER,
        device: desk,
        // A month so far: from its first day to yesterday (the previous month in its first week).
        go: () => {
            const yesterday = daysAgo(1);
            const [year, month, date] = yesterday.split('-').map(Number);
            const first = Number(date) < 7 ? new Date(Date.UTC(year, month - 2, 1)) : new Date(Date.UTC(year, month - 1, 1));

            return `/reports/cost?from=${first.toISOString().slice(0, 10)}&to=${yesterday}`;
        },
    },
    payroll: {
        as: OWNER,
        device: desk,
        // The latest payroll that was paid.
        go: async (page) => {
            await page.goto(`${base}/payroll`);

            return page.locator('tr', { hasText: 'مصروف' }).first().locator('a[href*="/payroll/"]').first().getAttribute('href');
        },
    },
    initiative: {
        as: OWNER,
        device: desk,
        go: async (page) => {
            await page.goto(`${base}/initiatives`);

            return page.getByRole('link', { name: 'خبز الشتاء للنازحين' }).first().getAttribute('href');
        },
    },
    invoice: {
        as: OWNER,
        device: { viewport: { width: 390, height: 600 }, deviceScaleFactor: 2 },
        full: true,
        // The latest invoice on the shelter's statement, printed: it names who took the bread.
        go: async (page) => {
            const statement = await shots.statement.go(page);
            await page.goto(new URL(statement, base).href);
            const href = await page.locator('a', { hasText: 'فاتورة' }).last().getAttribute('href');

            return `${href}/print`;
        },
    },
};

const names = wanted.length > 0 ? wanted : Object.keys(shots);
const unknown = names.filter((name) => !(name in shots));

if (unknown.length > 0) {
    console.error(`Unknown screenshot: ${unknown.join(', ')}. Known: ${Object.keys(shots).join(', ')}.`);
    process.exit(1);
}

const browser = await chromium.launch(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : { channel: 'chrome' });
let failed = false;

try {
    for (const name of names) {
        const shot = shots[name];
        const context = await browser.newContext({ ...shot.device, locale: 'ar', timezoneId: 'Asia/Gaza', colorScheme: 'light' });
        const page = await context.newPage();
        page.setDefaultTimeout(30_000);

        try {
            if (Array.isArray(shot.as)) {
                for (const [index, account] of shot.as.entries()) {
                    await signIn(page, account);
                    await page.goto(`${base}/sell`);

                    if (await page.getByText('لا توجد وردية مفتوحة').count() === 0) {
                        break;
                    }

                    if (index === shot.as.length - 1) {
                        console.warn(`${name}: no cashier has a shift open now; shot without one (take it in the day for the usual picture).`);
                    } else {
                        await context.clearCookies();
                    }
                }
            } else {
                await signIn(page, shot.as);
            }

            if (await page.getByText('نسخة عرض').count() > 0) {
                throw new Error('The app runs with DEMO_MODE on, and its banner would be in every shot. Serve it without DEMO_MODE.');
            }

            const target = typeof shot.go === 'function' ? await shot.go(page) : shot.go;
            await page.goto(new URL(target, base).href);
            await page.waitForLoadState('networkidle');
            await page.evaluate(() => document.fonts.ready);

            const brand = await page.evaluate(() => [...document.fonts].some((font) => /thmanyah/i.test(font.family) && font.status === 'loaded'));

            if (!brand) {
                throw new Error('Thmanyah Sans is not loaded: put its files in resources/fonts/thmanyah-sans and run npm run build.');
            }

            if (shot.before) {
                await shot.before(page);
                await page.waitForLoadState('networkidle');
            }

            // Nothing mid-animation, and no blinking cursor.
            await page.addStyleTag({ content: '*, *::before, *::after { animation: none !important; transition: none !important; caret-color: transparent !important; }' });
            await page.mouse.move(0, 0);
            await page.waitForTimeout(300);

            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
            await page.screenshot({ path: out(name), fullPage: Boolean(shot.full || shot.clip), clip: shot.clip ? await shot.clip(page) : undefined });
            console.log(`${name}.png${overflow > 0 ? `  (wider than the screen by ${overflow}px)` : ''}`);
        } catch (error) {
            failed = true;
            console.error(`${name} (at ${page.url()}): ${error.message.split('\n')[0]}`);

            if (/DEMO_MODE|Thmanyah/.test(error.message)) {
                break;
            }
        } finally {
            await context.close();
        }
    }
} finally {
    await browser.close();
}

process.exit(failed ? 1 : 0);
