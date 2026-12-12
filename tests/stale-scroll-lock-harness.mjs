// Runs Bootstrap's real Offcanvas and Modal (their scroll lock on <body>: ScrollBarHelper), assets/stale_scroll_lock.js
// and the apps' page cache (assets/native_page_cache.js prepareSnapshot) in jsdom for
// tests/StaleScrollLockScriptTest.php: a lock on <body> that no open overlay owns any more - its element replaced while
// open (a stream, a morph, a re-render) - is taken off the live page, and a kept copy of the page never carries one (it
// came back with every Back in the Android app: docs/features/mobile-apps/crash-reporting.md "Page does not scroll").
// Scenario names on stdin as JSON, one fact object per scenario on stdout.
//
// By hand: echo '["copyCarriesNoLock","sheetReplacedWhileOpen"]' | node tests/stale-scroll-lock-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/hub', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['document', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent']) {
    globalThis[name] = window[name];
}
globalThis.window = window;
globalThis.getComputedStyle = window.getComputedStyle.bind(window);

// Bootstrap's UMD bundle as the site's build uses it (5.2): Offcanvas + Modal with their ScrollBarHelper
const bootstrap = require('bootstrap');
const { installStaleScrollLockRelease, releaseStaleBodyLock } = await import('../assets/stale_scroll_lock.js');
const { prepareSnapshot, FETCHED_AT } = await import('../assets/native_page_cache.js');

installStaleScrollLockRelease(document, window);

// Bootstrap waits for a transition's end (or its duration + 5 ms); jsdom has none
const settle = (ms = 60) => new Promise((resolve) => setTimeout(resolve, ms));
const bodyStyle = () => document.body.getAttribute('style');
const lockedNow = () => document.body.style.overflow === 'hidden';

const SHEET = '<div class="offcanvas offcanvas-bottom" tabindex="-1" id="sheet"><div class="offcanvas-body"><button id="item">Hide</button></div></div>';
const MODAL = '<turbo-frame id="modal-frame"><div class="modal fade" tabindex="-1" id="modal"><div class="modal-dialog"><div class="modal-content">Detail</div></div></div></turbo-frame>';

// Turbo's visit: a new <body> in place (stamped as fetched now, as native_page_cache.js does), <html> stays
function page(html) {
    const body = document.createElement('body');
    body.setAttribute(FETCHED_AT, String(Date.now()));
    body.innerHTML = `<main><div id="feed">${html}</div><p>Home</p></main>`;
    document.body.replaceWith(body);
}

async function openSheet() {
    bootstrap.Offcanvas.getOrCreateInstance(document.getElementById('sheet')).show();
    await settle();
}

async function openModal() {
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modal')).show();
    await settle();
}

// What Turbo does when it keeps the page (the apps' Back): a copy of <body> goes through prepareSnapshot
function keepCopy() {
    const copy = document.body.cloneNode(true);
    const kept = prepareSnapshot(copy, true);

    return { kept, copyStyle: copy.getAttribute('style'), copyModalOpen: copy.classList.contains('modal-open') };
}

// A stream that replaces the part of the page holding the open overlay (its element goes, Bootstrap never closes it).
// Nothing else is touched: an offcanvas's backdrop sits in the sheet's parent (goes along), a modal's on <body> (stays)
async function streamReplaces(id, html = '<p>Updated</p>') {
    document.dispatchEvent(new CustomEvent('turbo:before-stream-render', { cancelable: true, detail: {} }));
    document.getElementById(id).innerHTML = html;
    await settle(5);
}

const scenarios = {
    // The Android walk's state: <body> locked by an inline style, nothing open - the copy for Back must not keep it
    async copyCarriesNoLock() {
        page('');
        document.body.style.overflow = 'hidden';
        document.body.style.paddingRight = '0px';
        const copy = keepCopy();

        return { ...copy, liveStillLocked: lockedNow() };
    },

    // A page with its sheet open is not kept at all (as before) and its lock stays on the live page
    async openSheetKeepsItsLock() {
        page(SHEET);
        await openSheet();
        const lockedOpen = lockedNow();
        const copy = keepCopy();
        document.dispatchEvent(new Event('turbo:render'));
        document.dispatchEvent(new CustomEvent('msp:shown-again'));

        return { lockedOpen, kept: copy.kept, lockedAfterEvents: lockedNow() };
    },

    // The sheet's own close takes its lock off (Bootstrap), nothing else needed
    async sheetClosedNormally() {
        page(SHEET);
        await openSheet();
        bootstrap.Offcanvas.getInstance(document.getElementById('sheet')).hide();
        await settle();

        return { locked: lockedNow() };
    },

    // The burst's case: the part of the page holding the open sheet replaced by a stream - the lock goes with it
    async sheetReplacedWhileOpen() {
        page(SHEET);
        await openSheet();
        const lockedOpen = lockedNow();
        await streamReplaces('feed');

        return { lockedOpen, lockedAfter: lockedNow(), style: bodyStyle(), copy: keepCopy() };
    },

    // The modal in the modal frame replaced while open: its backdrop stays on <body> (a dimmed page nobody can tap -
    // not this bug) and the lock under a backdrop is never taken off; with the backdrop gone too, the lock goes
    async modalReplacedWhileOpen() {
        page(MODAL);
        await openModal();
        const openBefore = document.body.classList.contains('modal-open') && lockedNow();
        await streamReplaces('modal-frame', '');
        const underBackdrop = { backdrops: document.querySelectorAll('.modal-backdrop').length, locked: lockedNow() };
        document.querySelectorAll('.modal-backdrop').forEach((backdrop) => backdrop.remove());
        document.dispatchEvent(new Event('turbo:render'));

        return { openBefore, underBackdrop, modalOpen: document.body.classList.contains('modal-open'), lockedAfter: lockedNow() };
    },

    // A lock left on the live page (any cause) goes when the next thing is put in place: a render, a page refreshed in
    // place, the tab shown again
    async liveLockSwept() {
        const facts = {};
        for (const name of ['turbo:render', 'turbo:load', 'msp:page-refreshed', 'msp:shown-again']) {
            page('');
            document.body.style.overflow = 'hidden';
            document.dispatchEvent(new CustomEvent(name));
            facts[name] = lockedNow();
        }

        return facts;
    },

    // Bootstrap's copies of the styles before (data-bs-*) are put back, the page's own styles stay
    async bootstrapCopiesRestored() {
        page('<nav class="fixed-top" id="bar" data-bs-padding-right="4px" style="padding-right: 19px"></nav>');
        document.body.setAttribute('data-bs-overflow', 'auto');
        document.body.style.overflow = 'hidden';
        document.body.style.color = 'red';
        const released = releaseStaleBodyLock(document.body);
        const bar = document.getElementById('bar');

        return {
            released,
            overflow: document.body.style.overflow,
            color: document.body.style.color,
            copyAttribute: document.body.hasAttribute('data-bs-overflow'),
            barPadding: bar.style.paddingRight,
            again: releaseStaleBodyLock(document.body),
        };
    },

    // The site search's own lock (the class on <body>) is its own - never taken off from here
    async searchKeepsItsLock() {
        page('<div class="ss-overlay"></div>');
        document.body.classList.add('global-search-shown');
        document.body.style.overflow = 'hidden';
        document.dispatchEvent(new Event('turbo:render'));
        const open = lockedNow();
        // Its fade: the class goes first, the lock when the overlay is hidden
        document.body.classList.remove('global-search-shown');
        document.dispatchEvent(new Event('turbo:render'));
        const fading = lockedNow();

        return { locked: open, fading };
    },
};

const names = JSON.parse(readFileSync(0, 'utf8'));
const answers = [];

for (const name of names) {
    try {
        answers.push(await scenarios[name]());
    } catch (error) {
        answers.push({ crashed: String(error && error.stack ? error.stack : error) });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
