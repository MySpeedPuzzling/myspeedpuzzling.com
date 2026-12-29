// "Move to…" from tick to tick, frame by frame, in a real browser: fails when something moves that nobody touched
// (docs/design-system/windows.md "A window that stands still"). By hand only: CI runs no browser tests at present, there
// WindowStandsStillTest holds the order of things. It moves two puzzles: use a test database.
//
//   PLAYWRIGHT=/path/to/node_modules/playwright LOGIN=you@example.test PASSWORD=… \
//     node tests/window-stands-still-frames.mjs http://127.0.0.1:18000 /en/collection/<id> "<another collection of the player>" [times slower, 6]
//
// The collection has 12 puzzles or more. The keyboard is a page that gets lower, as in the Android app.

import { createRequire } from 'node:module';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT ?? 'playwright');
const [site, page, target, slower = '6'] = process.argv.slice(2);
const HIGH = 844;
// Lower than the 26em under which the player's header lets go of its place (_player-header-slim.scss)
const WITH_KEYBOARD = 400;

const browser = await chromium.launch({ args: ['--mute-audio'] });
const context = await browser.newContext({ viewport: { width: 390, height: HIGH }, isMobile: true, hasTouch: true, serviceWorkers: 'block' });
const tab = await context.newPage();
await tab.goto(`${site}/login`);
await tab.fill('input[type=email]', process.env.LOGIN);
await tab.fill('input[type=password]', process.env.PASSWORD);
await tab.press('input[type=password]', 'Enter');
await tab.waitForURL((url) => !url.pathname.endsWith('/login'));
await tab.goto(site + page, { waitUntil: 'load' });
await tab.addStyleTag({ content: '.sf-toolbar { display: none !important }' });

const devtools = await context.newCDPSession(tab);
await devtools.send('Emulation.setCPUThrottlingRate', { rate: Number(slower) });
const keyboard = (up) => devtools.send('Emulation.setDeviceMetricsOverride', { width: 390, height: up ? WITH_KEYBOARD : HIGH, deviceScaleFactor: 1, mobile: true });
// The answer takes its time: the waiting window is seen, and the content has to take its place
await tab.route((url) => /\/selected\/move$/.test(url.pathname), async (route) => {
    await new Promise((resolve) => setTimeout(resolve, 1500));
    await route.continue();
});

await tab.evaluate(() => {
    window.recorded = [];
    window.step = '';
    const place = (selector) => {
        const element = [...document.querySelectorAll(selector)].find((one) => one.getClientRects().length > 0);

        return element ? element.getBoundingClientRect() : null;
    };
    const look = () => {
        const shown = place('#dynamic-modal-container.show .modal-content');
        const inside = (selector) => (shown && place(`#dynamic-modal-container ${selector}`)?.top - shown.top) || null;
        window.recorded.push({
            step: window.step,
            screen: window.innerHeight,
            top: shown?.top ?? null,
            height: shown?.height ?? null,
            field: inside('.modal-body .form-control:not(.ts-hidden-accessible)'),
            button: inside('.form-end-main'),
            header: place('.player-slim')?.top ?? null,
            row: place('[data-stays]')?.top ?? null,
            focus: document.activeElement?.tagName ?? '',
        });
        requestAnimationFrame(look);
    };
    requestAnimationFrame(look);
});
const step = (name) => tab.evaluate((now) => { window.step = now; }, name);
const inSight = () => tab.locator('.collection-select-check').evaluateAll((all) => all.map((box, index) => [index, box.getBoundingClientRect().top]).filter(([, top]) => top > 260 && top < 640).map(([index]) => index));

await tab.evaluate(() => window.scrollTo({ top: 900, behavior: 'instant' }));
await tab.waitForTimeout(600);
const boxes = await inSight();
await tab.evaluate((index) => document.querySelectorAll('.collection-select-check')[index].closest('[id^="library-"]').setAttribute('data-stays', ''), boxes[0] - 1);
for (const index of boxes.slice(0, 2)) {
    await tab.locator('.collection-select-check').nth(index).tap();
}

await step('opens');
await tab.locator('.collection-selection-bar .btn-primary').tap();
await tab.waitForSelector('.modal.show form .ts-control');
await tab.waitForTimeout(1500);
await step('keyboard');
await tab.locator('.modal.show .ts-control').tap();
await keyboard(true);
await tab.waitForTimeout(1500);
await step('chosen');
await tab.locator('.modal.show .ts-dropdown .option', { hasText: target }).first().tap();
await keyboard(false);
await tab.waitForTimeout(1500);
await step('saved');
await tab.locator('.modal.show .form-end-main').tap();
await tab.waitForSelector('.floating-message');
await tab.waitForTimeout(1000);
const frames = await tab.evaluate(() => window.recorded);
await browser.close();

const faults = [];
const during = (name) => frames.filter((frame) => frame.step === name && frame.top !== null);
const differ = (values) => Math.max(...values) - Math.min(...values) > 1;
const opens = during('opens');

if (opens.some((frame, index) => index > 0 && frame.top > opens[index - 1].top + 1)) {
    faults.push('the window goes back down while it opens');
}
for (const name of ['height', 'field', 'button']) {
    if (differ(opens.map((frame) => frame[name]))) {
        faults.push(`${name} changes while the window opens`);
    }
}
if (opens.some((frame) => frame.focus === 'INPUT')) {
    faults.push('the field has the focus before a tap');
}
for (const name of ['keyboard', 'chosen']) {
    const places = new Set(during(name).map((frame) => `${Math.round(frame.top)}/${Math.round(frame.height)}`));

    if (places.size > 2) {
        faults.push(`${name}: the window moves more than once (${[...places].join(' ')})`);
    }
}
const withWindow = frames.filter((frame) => frame.top !== null);
for (const name of ['header', 'row']) {
    if (differ(withWindow.map((frame) => frame[name]))) {
        faults.push(`${name} moves behind the window`);
    }
}

console.log(faults.length === 0 ? `Nothing moved that was not touched (${frames.length} frames)` : faults.join('\n'));
process.exit(faults.length === 0 ? 0 : 1);
