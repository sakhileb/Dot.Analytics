// EA-5: an automated accessibility check of Dot.Analytics' pages, signed in and signed out, in both colour schemes and at
// phone and desktop width. Run by the `accessibility` job in .github/workflows/ci.yml against `php artisan serve` with a
// throwaway local account and the seeded demo company on a scratch database. Fails on any serious or critical WCAG 2.2
// A/AA violation or a page that scrolls sideways. An automated scan is not proof of full accessibility; it stops regressions.
//   BASE=http://127.0.0.1:8000 EMAIL=... PASSWORD=... node tests/a11y/axe-pages.mjs
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const base = process.env.BASE ?? 'http://127.0.0.1:8000';
const signedIn = ['/dashboard', '/workspace/figures', '/workspace/insights', '/workspace/briefing', '/workspace/ask', '/workspace/reports', '/workspace/sources', '/me', '/me/preferences', '/me/alerts', '/search?q=growth'];
const open = ['/', '/privacy-policy', '/terms-of-service', '/cookies'];
const variants = [
    { name: 'desktop-light', viewport: { width: 1280, height: 900 }, colorScheme: 'light' },
    { name: 'desktop-dark', viewport: { width: 1280, height: 900 }, colorScheme: 'dark' },
    { name: 'phone-light', viewport: { width: 375, height: 812 }, colorScheme: 'light' },
    { name: 'phone-dark', viewport: { width: 375, height: 812 }, colorScheme: 'dark' },
];

const browser = await chromium.launch();
let failures = 0;

async function check(page, variant, path) {
    const response = await page.goto(`${base}${path}`, { waitUntil: 'networkidle' });
    if (!response || response.status() >= 400) {
        console.log(`FAIL ${variant.name} ${path}: HTTP ${response?.status()}`);
        failures++;
        return;
    }
    // The overview's rows arrive with a short entrance animation; a scan mid-fade reads half-transparent text.
    await page.waitForTimeout(2500);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (overflow > 1) {
        console.log(`FAIL ${variant.name} ${path}: page scrolls sideways by ${overflow}px`);
        failures++;
    }
    const titles = await page.evaluate(() => ({ title: document.title, h1: document.querySelectorAll('h1').length }));
    if (titles.h1 !== 1 || /^(Sign in)/.test(titles.title) && !path.startsWith('/login')) {
        console.log(`FAIL ${variant.name} ${path}: needs one h1 and its own title (h1=${titles.h1}, title="${titles.title}")`);
        failures++;
    }
    if (process.env.SHOTS) {
        await page.screenshot({ path: `${process.env.SHOTS}/${variant.name}${path.replace(/[^a-z0-9]+/gi, '_').slice(0, 60)}.png`, fullPage: true });
    }
    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    const blocking = result.violations.filter((v) => ['serious', 'critical'].includes(v.impact));
    const minor = result.violations.filter((v) => !['serious', 'critical'].includes(v.impact));
    if (blocking.length > 0) {
        failures += blocking.length;
        for (const v of blocking) {
            console.log(`FAIL ${variant.name} ${path}: ${v.id} (${v.impact}) x${v.nodes.length}: ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`);
        }
    } else {
        console.log(`ok   ${variant.name} ${path}${minor.length ? ` (minor: ${minor.map((v) => v.id).join(', ')})` : ''}`);
    }
}

for (const variant of variants) {
    const context = await browser.newContext({ viewport: variant.viewport, colorScheme: variant.colorScheme });
    const page = await context.newPage();

    for (const path of open) {
        await check(page, variant, path);
    }

    await page.goto(`${base}/login`);
    await page.fill('input[name=email]', process.env.EMAIL);
    await page.fill('input[name=password]', process.env.PASSWORD);
    await Promise.all([page.waitForURL(/\/dashboard/), page.click('button[type=submit]')]);

    for (const path of signedIn) {
        await check(page, variant, path);
    }

    await context.close();
}

await browser.close();
console.log(failures === 0 ? 'axe: no serious or critical violations' : `axe: ${failures} serious or critical violation(s)`);
process.exit(failures === 0 ? 0 : 1);
