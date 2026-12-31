// "This takes longer than usual. Try again" under "Show more" (assets/show_more_late.js with the real live_lost_request.js, in jsdom)
// for tests/ShowMoreLateScriptTest.php. Prints what a person has in front of them after every step as JSON.

import { createRequire } from 'node:module';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const clock = createVirtualClock();

// The ring ends its ten seconds (`show-more-late`, _show-more.scss)
const tenSeconds = (window, ring, animationName = 'show-more-late', pseudoElement = '') => {
    const event = new window.Event('animationend', { bubbles: true });
    event.animationName = animationName;
    event.pseudoElement = pseudoElement;
    ring.dispatchEvent(event);
};

const page = async (isLive) => {
    const { window } = new JSDOM(`<!doctype html><html><head><style>.d-none { display: none } [data-bringing] .show-more-ring { display: inline-block !important }</style></head><body><div id="toast-container" data-slow-text="It takes long." data-again-text="Try again"></div>
        <div id="list"${isLive ? ' data-controller="live"' : ''}><div class="show-more">
            <button id="more" class="show-more-button">Show 50 more <span class="btn-ring show-more-ring d-none" data-show-more-wheel></span></button>
            <p class="show-more-count">50 of 200 <button id="all">Show all</button></p>
        </div></div></body></html>`, { pretendToBeVisual: true });

    for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
        globalThis[name] = name === 'window' ? window : window[name];
    }

    installVirtualClock(clock, [window]);
    const { installShowMoreLate } = await import('../assets/show_more_late.js');
    const { installLiveLostRequest } = await import('../assets/live_lost_request.js');
    installLiveLostRequest(window.document);
    installShowMoreLate(window.document);

    const { document } = window;
    const list = document.getElementById('list');
    const more = document.getElementById('more');
    const ring = document.querySelector('.show-more-ring');
    const pressed = [];
    const letGo = [];
    const waits = (yes) => {
        ring.classList.toggle('d-none', !yes);
        more.disabled = yes;
    };

    return {
        window, document, list, more, ring, pressed, letGo, waits,
        press: (id) => document.getElementById(id).click(),
        tryAgain: () => document.querySelector('.show-more-late .ls-again').click(),
        look: () => ({
            words: [...document.querySelectorAll('p.show-more-late')].map((words) => words.textContent),
            ring: !ring.classList.contains('d-none'),
            off: more.disabled,
            pressed: [...pressed],
        }),
    };
};

// A list with a script of its own: it hears `show-more:again` and lets its question go
const ownScript = async () => {
    const it = await page(false);
    it.document.querySelectorAll('#more, #all').forEach((button) => button.addEventListener('click', () => {
        it.pressed.push(button.id);
        it.waits(true);
    }));
    it.list.addEventListener('show-more:again', () => {
        it.letGo.push('script');
        it.waits(false);
    });

    return it;
};

// A Live component with a server that never answers
const liveList = async () => {
    const it = await page(true);
    const hooks = {};
    const component = {
        element: it.list,
        name: 'List',
        on: (name, hook) => (hooks[name] ??= []).push(hook),
        off: (name, hook) => { hooks[name] = hooks[name].filter((one) => one !== hook); },
        backend: { makeRequest: () => ({ promise: new Promise(() => {}), actions: ['showMore'], updatedModels: [], isResolved: false }) },
    };
    it.list.dispatchEvent(new it.window.CustomEvent('live:connect', { bubbles: true, detail: { component } }));
    it.more.addEventListener('click', () => {
        it.pressed.push('more');
        it.waits(true);
        const request = component.backend.makeRequest();
        component.backendRequest = request;
        // As the library: any answer ends the request, its loading states go
        request.promise.then(({ status }) => {
            it.letGo.push(status);
            component.backendRequest = null;
            it.waits(false);
        });
    });

    return it;
};

const facts = {};

for (const [name, make, button] of [['own script', ownScript, 'more'], ['show all', ownScript, 'all'], ['live', liveList, 'more']]) {
    const it = await make();
    it.press(button);
    tenSeconds(it.window, it.ring, 'show-more-ring');
    const early = it.look().words;
    tenSeconds(it.window, it.ring);
    const late = it.look();
    it.tryAgain();
    await clock.advance(20);
    facts[name] = { early, late, again: it.look(), letGo: it.letGo, focus: it.document.activeElement.id };
}

{
    const it = await ownScript();
    it.press('more');
    tenSeconds(it.window, it.ring);
    it.waits(false);
    await clock.advance(20);
    facts['the answer comes'] = it.look();
}

{
    // One puzzle's times (times_board_controller.js): an attribute shows the ring, its class stays
    const it = await ownScript();
    it.list.addEventListener('show-more:again', () => it.more.removeAttribute('data-bringing'));
    it.more.addEventListener('click', () => {
        it.waits(false);
        it.more.setAttribute('data-bringing', 'wheel');
    });
    it.press('more');
    tenSeconds(it.window, it.ring);
    it.document.body.classList.add('something-else');
    await clock.advance(20);
    const late = it.look().words;
    it.tryAgain();
    await clock.advance(20);
    facts['a ring shown by an attribute'] = { late, again: it.look().words, pressed: it.look().pressed };
}

// The gap among one puzzle's times: no ring in the page, the stylesheet draws it on the arrow or on the button itself
for (const [name, inside] of [['on the arrow', '<i class="lb-reveal-icon"></i>'], ['on the button', '']]) {
    const it = await ownScript();
    const pressed = [];
    it.list.insertAdjacentHTML('beforeend', `<form class="lb-reveal-form"><button type="button" id="gap" class="lb-gap-button">${inside}Show 101-150</button></form>`);
    const gap = it.document.getElementById('gap');
    gap.addEventListener('click', () => {
        pressed.push('gap');
        gap.setAttribute('data-bringing', inside === '' ? 'words' : 'icon');
    });
    it.list.addEventListener('show-more:again', () => gap.removeAttribute('data-bringing'));
    const words = () => [...it.document.querySelectorAll('p.show-more-late')].map((line) => [line.previousElementSibling.id, line.textContent]);
    gap.click();
    tenSeconds(it.window, gap.querySelector('i') ?? gap, 'show-more-late', '::after');
    it.document.body.classList.add('something-else');
    await clock.advance(20);
    const late = words();
    it.tryAgain();
    await clock.advance(20);
    const again = { words: words(), pressed: [...pressed], focus: it.document.activeElement.id };
    tenSeconds(it.window, gap.querySelector('i') ?? gap, 'show-more-late', '::after');
    const lateAgain = words().length;
    gap.removeAttribute('data-bringing');
    await clock.advance(20);
    facts[`a gap, its ring ${name}`] = { late, again, lateAgain, answered: words(), pressed };
}

{
    // A Live component and a frame draw the end of the list anew, or take it away
    const it = await ownScript();
    it.press('more');
    tenSeconds(it.window, it.ring);
    it.document.querySelector('.show-more-button').remove();
    await clock.advance(20);
    facts['the button is gone'] = it.look().words;
}

if (clock.errors.length > 0) {
    throw clock.errors[0];
}

process.stdout.write(JSON.stringify(facts));
process.exit(0);
