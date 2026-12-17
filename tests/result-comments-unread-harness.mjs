// The thread's seen beacon (assets/controllers/result_comments_controller.js, the real Stimulus in jsdom) for
// tests/ResultCommentsUnreadScriptTest.php - docs/features/home-feed/phase-4-comments.md "Unread mark": a thread with
// "N new" in view for a second POSTs once, and on the 204 every "N new" of its result on the page goes (the feed card
// under the modal too) with the entries' names put back; a thread out of view sends nothing; a failed POST keeps the
// marks; a thread re-rendered without the beacon (a stream answer after writing) clears them by itself; a copy put back
// on the page (the apps' Back) never sends again. Prints the observed facts as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

// The comments entry as result_social/_comments_entry.html.twig renders it, and a thread as _thread.html.twig does
const entry = (time, count, unread) => `<a class="post-action post-comments" href="#" data-rc-time="${time}" data-rc-label="Comments, ${count}" aria-label="Comments, ${count}${unread !== '' ? `, ${unread}` : ''}">`
    + `<span class="post-count rc-entry-n-${time}">${count}</span><span class="post-unread rc-entry-unread-${time}">${unread}</span></a>`;
const thread = (time, beacon) => `<section class="rc-thread" id="comments-${time}" data-controller="result-comments" data-result-comments-time-value="${time}"`
    + (beacon ? ` data-result-comments-seen-url-value="/en/result/${time}/comments/seen" data-result-comments-token-value="csrf-token"` : '')
    + '></section>';

const html = '<!doctype html><html><body>'
    // A: the feed card under the modal and the detail's entry, its thread in view
    + `<div id="feed">${entry('a', 2, '2 new')}${entry('b', 1, '1 new')}${entry('c', 3, '1 new')}</div>`
    + `<div id="detail">${entry('a', 2, '2 new')}${thread('a', true)}${thread('b', true)}${thread('c', true)}</div>`
    + '</body></html>';
const dom = new JSDOM(html, { url: 'https://msp.test/en/result/a', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'FormData', 'requestAnimationFrame']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
globalThis.getComputedStyle = window.getComputedStyle.bind(window);
globalThis.CSS = window.CSS?.escape ? window.CSS : { escape: (value) => String(value).replace(/[^a-zA-Z0-9_-]/g, (c) => `\\${c}`) };

// Which threads are "in view": the observer reports what this says
const inView = { a: true, b: false, c: true };
const observed = [];
globalThis.IntersectionObserver = class {
    constructor(callback) {
        this.callback = callback;
    }

    observe(element) {
        observed.push(element.id);
        const time = element.dataset.resultCommentsTimeValue;
        setTimeout(() => this.callback([{ target: element, isIntersecting: inView[time] === true }]), 0);
    }

    disconnect() {}
};

// c's POST fails (no 2xx), the others answer 204
const posts = [];
globalThis.fetch = async (url, options) => {
    posts.push({ url, token: options.body.get('_token'), method: options.method });

    return { ok: !url.includes('/c/') };
};

const { Application } = await import('@hotwired/stimulus');
const { default: ResultCommentsController } = await import('../assets/controllers/result_comments_controller.js');
const application = Application.start(window.document.documentElement);
application.register('result-comments', ResultCommentsController);

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const marks = (time) => Array.from(window.document.querySelectorAll(`.rc-entry-unread-${time}`)).map((slot) => slot.textContent);
const labels = (time) => Array.from(window.document.querySelectorAll(`.post-comments[data-rc-time="${time}"]`)).map((link) => link.getAttribute('aria-label'));

await wait(300);
// Before a second in view: nothing sent yet
const earlyPosts = posts.length;

await wait(1000);
const afterSecond = {
    posts: posts.map((post) => `${post.method} ${post.url} ${post.token}`),
    a: { marks: marks('a'), labels: labels('a'), beacon: window.document.getElementById('comments-a').getAttribute('data-result-comments-seen-url-value') },
    b: marks('b'),
    c: marks('c'),
};

// The thread of a is put back on the page (a kept copy shown again): it never sends again
const detail = window.document.getElementById('detail');
const threadA = window.document.getElementById('comments-a');
threadA.remove();
await wait(20);
detail.appendChild(threadA);
await wait(1300);
const afterReconnect = posts.length;

// b's thread (never in view) re-rendered without the beacon (a stream answer after writing): cleared by itself
window.document.getElementById('comments-b').removeAttribute('data-result-comments-seen-url-value');
await wait(50);
const bWithoutBeacon = { marks: marks('b'), labels: labels('b') };

// Arriving by a comment bubble (?focus=comments) inside the site modal: with a mouse the cursor is in the field, also
// after Bootstrap took the focus to the modal itself; on touch the keyboard never comes up by itself
// The controller scrolls to the thread first, then focuses: its scroll is the sign, however slow the machine is
let scrolled = () => {};
window.Element.prototype.scrollIntoView = () => scrolled();
const arrive = async (pointer) => {
    window.matchMedia = () => ({ matches: pointer === 'mouse' });
    const modal = window.document.createElement('div');
    modal.className = 'modal';
    modal.tabIndex = -1;
    modal.innerHTML = '<section data-controller="result-comments" data-result-comments-time-value="d" data-result-comments-focus-value="comments"><textarea data-result-comments-target="field"></textarea></section>';
    const arrival = new Promise((resolve) => { scrolled = resolve; });
    window.document.body.appendChild(modal);
    await arrival;
    await wait(0);
    const arrived = window.document.activeElement.tagName;
    modal.focus();
    modal.dispatchEvent(new window.Event('shown.bs.modal', { bubbles: true }));
    const shown = window.document.activeElement.tagName;
    modal.remove();

    return [arrived, shown];
};
const arrivals = { mouse: await arrive('mouse'), touch: await arrive('touch') };

process.stdout.write(JSON.stringify({ earlyPosts, observed, afterSecond, afterReconnect, bWithoutBeacon, arrivals }));
process.exit(0);
