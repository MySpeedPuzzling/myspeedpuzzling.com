// Drives assets/online_venue_live.js (the online venue's waiting page and attendance view, docs/features/
// online-competitions/venue.md §3) with a fake clock, fake timers and a fake stream - prints {scenario: "ok"|reason}.
import { formControlKeyOf, FreshControls, HeldList, restoreState, restoreTicks, stateOf, swallowFreshTap, ticksOf, VenueLive, SIGNAL_TYPE, waitingCountOf } from '../assets/online_venue_live.js';

function world({ visible = true, movesOnAt = Infinity, pollMs = 5000 } = {}) {
    const timers = [];
    let now = 0;
    let stream = null;
    let asks = 0;
    const state = { visible };

    const live = new VenueLive({
        hubUrl: 'https://hub.example/.well-known/mercure',
        topic: '/online-venue/check-in/x',
        pollMs,
        ask: async () => {
            asks += 1;

            return asks >= movesOnAt;
        },
        isVisible: () => state.visible,
        schedule: (task, ms) => {
            const timer = { at: now + ms, task, cancelled: false };
            timers.push(timer);

            return timer;
        },
        cancel: (timer) => {
            if (timer) {
                timer.cancelled = true;
            }
        },
        random: () => 0.5,
        createEvents: (options) => {
            stream = { options, closed: false, start() {}, close() { this.closed = true; }, isLive: () => true };

            return stream;
        },
    });

    return {
        live,
        state,
        get stream() { return stream; },
        get asks() { return asks; },
        async advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = timers.filter((t) => !t.cancelled && t.at <= until).sort((a, b) => a.at - b.at)[0];

                if (!due) {
                    break;
                }

                due.cancelled = true;
                now = due.at;
                due.task();
                await Promise.resolve();
                await Promise.resolve();
            }

            now = until;
        },
    };
}

const results = {};

async function scenario(name, run) {
    try {
        const failure = await run();
        results[name] = failure ?? 'ok';
    } catch (e) {
        results[name] = String(e);
    }
}

await scenario('a signal asks within the jitter, nothing else does', async () => {
    const w = world();
    w.live.start();
    w.stream.options.onMessage({ type: 'something.else' });
    await w.advance(2000);
    if (w.asks !== 0) return `asked ${w.asks} times on another message`;
    w.stream.options.onMessage({ type: SIGNAL_TYPE });
    await w.advance(1000);
    return w.asks === 1 ? null : `asked ${w.asks} times after a signal`;
});

await scenario('without a poll only the stream asks, once when it opens and on each signal', async () => {
    const w = world({ pollMs: null });
    w.live.start();
    if (w.stream.options.refreshOnFirstOpen !== true) return 'a signal sent before the stream was open is never noticed';
    await w.advance(3600000);
    if (w.asks !== 0) return `asked ${w.asks} times by itself`;
    w.stream.options.onMessage({ type: SIGNAL_TYPE });
    await w.advance(2000);
    if (w.asks !== 1) return `asked ${w.asks} times after a signal`;
    const polled = world();
    polled.live.start();
    return polled.stream.options.refreshOnFirstOpen === false ? null : 'a polled page asks on the first open too';
});

await scenario('polling asks behind the stream', async () => {
    const w = world();
    w.live.start();
    await w.advance(16000);
    return w.asks === 3 ? null : `asked ${w.asks} times in 16 s`;
});

await scenario('a hidden page waits and asks once shown', async () => {
    const w = world({ visible: false });
    w.live.start();
    await w.advance(16000);
    if (w.asks !== 0) return `asked ${w.asks} times while hidden`;
    w.state.visible = true;
    w.live.onVisible();
    await w.advance(10);
    return w.asks === 1 ? null : `asked ${w.asks} times once shown`;
});

await scenario('an answer that moves on stops everything', async () => {
    const w = world({ movesOnAt: 1 });
    w.live.start();
    await w.advance(6000);
    await w.advance(20000);
    if (!w.stream.closed) return 'the stream stayed open';
    return w.asks === 1 ? null : `asked ${w.asks} times`;
});

await scenario('the subscription is public and of the page topic', async () => {
    const w = world();
    w.live.start();
    const subscription = w.stream.options.subscription;
    return subscription.public === true && subscription.topics[0] === '/online-venue/check-in/x' ? null : JSON.stringify(subscription);
});

await scenario('a swapped list keeps the rounds the host ticked', async () => {
    const list = (boxes) => ({ querySelectorAll: () => boxes });
    const ticks = ticksOf(list([{ id: 'next', checked: false }, { id: 'later', checked: true }]));
    const swapped = [{ id: 'next', checked: true }, { id: 'later', checked: false }, { id: 'new', checked: true }];
    restoreTicks(list(swapped), ticks);
    return JSON.stringify(swapped.map((box) => box.checked)) === '[false,true,true]' ? null : JSON.stringify(swapped);
});

await scenario('a swapped list keeps who the host said the partners are', async () => {
    // Answers a selector the way a page does - by the types it names
    const list = (radios) => ({ querySelectorAll: (selector) => (selector.includes('[type="radio"]') ? radios : []) });
    const ticks = ticksOf(list([{ id: 'ben', checked: false }, { id: 'new', checked: true }]));
    const swapped = [{ id: 'ben', checked: true }, { id: 'new', checked: false }];
    restoreTicks(list(swapped), ticks);
    return JSON.stringify(swapped.map((radio) => radio.checked)) === '[false,true]' ? null : JSON.stringify(swapped);
});

await scenario('a suggestion nobody touched goes with the list that made it', async () => {
    const list = (radios) => ({ querySelectorAll: () => radios });
    // Nora was the one clear answer; she has come since, and a host has to say it
    const ticks = ticksOf(list([{ id: 'nora', checked: true, defaultChecked: true }, { id: 'new', checked: false, defaultChecked: false }]));
    const swapped = [{ id: 'nora', checked: false }, { id: 'new', checked: false }];
    restoreTicks(list(swapped), ticks);
    return swapped.some((radio) => radio.checked) ? JSON.stringify(swapped) : null;
});

// The little of a page the swap needs: rows on the screen with a text field, an opened question and a button
function page({ rowsAbove = 0, typed = 'Pat Twin', open = false, answered = false }) {
    const focused = [];
    const row = {
        dataset: { venueWaiting: 'a' },
        querySelector: () => null,
        getBoundingClientRect: () => ({ top: 100 + rowsAbove * 60, bottom: 160 + rowsAbove * 60 }),
    };
    const field = { id: 'venue-name-a', value: typed, defaultValue: 'Pat Twin' };
    const details = { id: 'venue-new-a', open };
    const button = {
        id: '',
        attributes: [{ name: 'type', value: 'submit' }, { name: 'data-venue-decline', value: '' }],
        closest: () => row,
        focus: () => focused.push('decline'),
    };
    const root = {
        contains: () => true,
        querySelectorAll: (selector) => {
            if (selector.startsWith('input[type="text"]')) return [field];
            if (selector.startsWith('details')) return [details];
            if (selector.startsWith('[data-venue-waiting]')) return answered ? [] : [row];

            return [];
        },
        querySelector: (selector) => {
            if (answered) return null;

            return selector === '[data-venue-waiting="a"]' ? row : (selector.startsWith('[data-venue-waiting="a"] [data-venue-decline') ? button : null);
        },
    };

    return { root, field, details, button, focused };
}

await scenario('a swapped list keeps the typed name, the opened question, the focus and the place on the screen', async () => {
    const before = page({ typed: 'Pat Twin, Lyon', open: true });
    const state = stateOf(before.root, before.button);
    const after = page({ rowsAbove: 1 });
    let scrolled = 0;
    const found = restoreState(after.root, state, (by) => { scrolled = by; });
    if (!found || after.focused.length !== 1) return 'the focus was lost';
    if (after.field.value !== 'Pat Twin, Lyon') return `the typed name is now ${after.field.value}`;
    if (!after.details.open) return 'the question closed';
    return scrolled === 60 ? null : `scrolled by ${scrolled}`;
});

await scenario('a swap says when the row with the focus is gone', async () => {
    const before = page({});
    return restoreState(page({ answered: true }).root, stateOf(before.root, before.button)) === false ? null : 'the focus counts as kept';
});

await scenario('an answered row that is gone leaves the one below it where it stood', async () => {
    const row = (id, top, done = false) => ({
        dataset: { venueWaiting: id },
        querySelector: () => (done ? {} : null),
        getBoundingClientRect: () => ({ top, bottom: top + 100 }),
    });
    const list = (rows) => ({
        contains: () => false,
        querySelectorAll: (selector) => (selector.startsWith('[data-venue-waiting]') ? rows : []),
        querySelector: (selector) => rows.find((r) => selector === `[data-venue-waiting="${r.dataset.venueWaiting}"]`) ?? null,
    });
    const state = stateOf(list([row('above', -300), row('answered', 100, true), row('taken', 200), row('next', 300)]));
    let scrolled = 0;
    // Somebody else answered 'taken' meanwhile
    restoreState(list([row('above', -300), row('next', 100)]), state, (by) => { scrolled = by; });
    return scrolled === -200 ? null : `scrolled by ${scrolled}`;
});

function held({ blocked = () => false } = {}) {
    const timers = [];
    const shown = [];
    let now = 0;
    const list = new HeldList({
        apply: (html) => shown.push(`${html}@${now}`),
        isBlocked: blocked,
        now: () => now,
        schedule: (task, ms) => {
            const timer = { at: now + ms, task, cancelled: false };
            timers.push(timer);

            return timer;
        },
        cancel: (timer) => {
            if (timer) timer.cancelled = true;
        },
    });

    return {
        list,
        shown,
        advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = timers.filter((t) => !t.cancelled && t.at <= until).sort((a, b) => a.at - b.at)[0];
                if (!due) break;
                due.cancelled = true;
                now = due.at;
                due.task();
            }

            now = until;
        },
    };
}

await scenario('a list nobody touches changes at once', async () => {
    const w = held();
    w.list.offer('a');
    return w.shown.join() === 'a@0' ? null : w.shown.join();
});

await scenario('a list stands still until the host left it alone for 3 s, then the latest one comes', async () => {
    const w = held();
    w.list.touch();
    w.list.offer('old');
    w.advance(2000);
    w.list.touch();
    w.list.offer('new');
    w.advance(2900);
    if (w.shown.length !== 0) return `changed under the finger: ${w.shown.join()}`;
    w.advance(200);
    return w.shown.join() === 'new@5000' ? null : w.shown.join();
});

await scenario('a list waits for an answer on its way and one read before it is dropped', async () => {
    let sending = true;
    const w = held({ blocked: () => sending });
    w.list.offer('read before');
    w.advance(5000);
    if (w.shown.length !== 0) return `changed during an answer: ${w.shown.join()}`;
    sending = false;
    w.list.drop();
    w.advance(5000);
    if (w.shown.length !== 0) return `the old list came back: ${w.shown.join()}`;
    w.list.offer('read after');
    return w.shown.join() === 'read after@10000' ? null : w.shown.join();
});

await scenario('a tap on a button that appeared or moved a moment ago is the second half of a double tap', async () => {
    let now = 1000;
    const button = (id, top) => ({
        id: '',
        top,
        attributes: [{ name: 'data-venue-let-in-as', value: id }],
        closest: () => ({ dataset: { venueWaiting: id } }),
        getBoundingClientRect() { return { left: 10, top: this.top }; },
    });
    const stays = button('stays', 50);
    const answered = button('sophia', 100);
    const next = button('ethan', 200);
    let buttons = [stays, answered, next];
    const controls = new FreshControls({ root: { querySelectorAll: () => buttons }, now: () => now });
    if (buttons.some((b) => controls.isFresh(b))) return 'fresh before anything changed';

    // The list swapped in anew: Sophia is gone, Ethan's button lands where hers was
    const swappedStays = button('stays', 50);
    const swappedNext = button('ethan', 100);
    controls.around(() => { buttons = [swappedStays, swappedNext]; });
    now += 600;
    if (!controls.isFresh(swappedNext)) return 'the button that moved under the finger took the tap';
    if (controls.isFresh(swappedStays)) return 'a button that stayed in its place refused a tap';

    // Swapped again before that: as fresh as it was, not longer
    const again = button('ethan', 100);
    controls.around(() => { buttons = [swappedStays, again]; });
    if (!controls.isFresh(again)) return 'a second swap made the moved button tappable';
    now += 150;
    if (controls.isFresh(again)) return 'a tap after 750 ms was refused';

    const undo = button('undo', 100);
    controls.around(() => { buttons = [swappedStays, undo]; });
    return controls.isFresh(undo) ? null : 'a button that appeared took the tap';
});

await scenario('the hosts\' moderation list (rows without data-venue marks): a redraw keeps a button that stood still tappable, the one that moved or appeared waits, a swallowed tap is told', async () => {
    let now = 1000;
    // One render of the lounge's moderation list (templates/online_moderation/_lists.html.twig): every button its own form
    const render = (rows) => rows.map(([act, field, id, top, left = 10]) => {
        const hidden = [
            { name: '_token', value: `token-${Math.random()}` },
            { name: 'day', value: '2026-10-14' },
            { name: 'act', value: act },
            { name: field, value: id },
        ];
        const form = {
            getAttribute: (name) => (name === 'action' ? '/en/online-moderation/c1/act' : null),
            querySelectorAll: (selector) => (selector === 'input[type="hidden"]' ? hidden : []),
        };
        const button = {
            tagName: 'BUTTON', id: '', name: '', value: '', attributes: [],
            closest: (selector) => (selector === 'form' ? form : (selector === 'button, summary, a[href]' ? button : null)),
            getBoundingClientRect: () => ({ left, top }),
        };

        return button;
    });
    const rows = [
        ['let_speak', 'participant_id', 'olivia', 10], ['lower_hand', 'participant_id', 'olivia', 10, 120],
        ['let_speak', 'participant_id', 'arthur', 40], ['lower_hand', 'participant_id', 'arthur', 40, 120],
        ['answer_report', 'report_id', 'r1', 200],
    ];
    let buttons = render(rows);
    const root = { querySelectorAll: () => buttons };

    // The cause the re-walk saw: without a key every button of a redrawn list is new, so every click is refused for 0.7 s
    const unkeyed = new FreshControls({ root, now: () => now });
    unkeyed.around(() => { buttons = render(rows); });
    if (!unkeyed.isFresh(buttons[4])) return 'the old rule did not refuse a button that stood still - the cause is elsewhere';

    buttons = render(rows);
    const controls = new FreshControls({ root, now: () => now, keyOf: formControlKeyOf });
    // The same list again (a poll, another host's answer elsewhere): nothing moved, nothing refuses
    controls.around(() => { buttons = render(rows); });
    if (buttons.some((b) => controls.isFresh(b))) return 'a redraw of the same list refused a click';

    // Olivia was let speak: her row goes, Arthur's moves up under the finger, her Mute appears, the report stays
    controls.around(() => {
        buttons = render([
            ['let_speak', 'participant_id', 'arthur', 10], ['lower_hand', 'participant_id', 'arthur', 10, 120],
            ['mute', 'participant_id', 'olivia', 120],
            ['answer_report', 'report_id', 'r1', 200],
        ]);
    });
    const [arthurSpeak, , oliviaMute, report] = buttons;
    if (!controls.isFresh(arthurSpeak)) return 'Arthur\'s button moved under the finger and took the tap';
    if (!controls.isFresh(oliviaMute)) return 'a button that appeared took the tap';
    if (controls.isFresh(report)) return 'the report\'s button stood still and refused the click';

    const tap = (target, detail = 1) => {
        const event = { target, detail, prevented: false, stopped: false, preventDefault() { this.prevented = true; }, stopImmediatePropagation() { this.stopped = true; } };

        return [swallowFreshTap(event, controls), event];
    };
    const [swallowed, event] = tap(arthurSpeak);
    if (!swallowed || !event.prevented || !event.stopped) return 'a fresh tap went through or was swallowed without telling the page';
    if (tap(report)[0] || tap(report)[1].prevented) return 'a tap on a button that stood still was swallowed';
    if (tap(arthurSpeak, 0)[0]) return 'the keyboard was refused';
    now += 700;
    if (tap(arthurSpeak)[0]) return 'still refused after 700 ms';

    // Two people's same act are two controls; the CSRF token is no part of the key; a link is its address
    const [a, b] = render([['ban', 'participant_id', 'olivia', 0], ['ban', 'participant_id', 'arthur', 0]]);
    if (formControlKeyOf(a) === formControlKeyOf(b)) return 'two people\'s buttons share a key';
    if (formControlKeyOf(a) !== formControlKeyOf(render([['ban', 'participant_id', 'olivia', 0]])[0])) return 'the token changed the key';
    if (formControlKeyOf({ tagName: 'A', getAttribute: () => '/en/review/r1' }) !== 'a /en/review/r1') return 'a link has no key';

    // The hosts' controller (a Stimulus controller, no DOM here) is wired to both: its lists use the key, a swallowed
    // tap empties the old answer above the list
    const { readFileSync } = await import('node:fs');
    const host = readFileSync(new URL('../assets/controllers/online_messages_host_controller.js', import.meta.url), 'utf8');
    if (!/new FreshControls\(\{[^}]*keyOf:\s*formControlKeyOf/.test(host)) return 'the hosts\' lists do not match buttons by their form';
    if (!/swallowFreshTap\(event, this\.controls\)\s*&&\s*this\.hasSaidTarget\)\s*\{\s*this\.saidTarget\.textContent = ''/.test(host)) return 'a swallowed tap leaves the old answer';

    return null;
});

await scenario('a tap the moved list ignored is told to the host, and the words go with the next tap or by themselves', async () => {
    const { readFileSync } = await import('node:fs');
    const source = readFileSync(new URL('../assets/controllers/online_venue_live_controller.js', import.meta.url), 'utf8');
    const method = /\n    (ignoreFresh\(event\) \{[\s\S]*?\n    \})\n/.exec(source);
    if (method === null) return 'the controller has no ignoreFresh()';

    // The controller's own method, no DOM and no Stimulus here
    const timers = [];
    const { ignoreFresh } = new Function('swallowFreshTap', 'CHANGED_MS', 'setTimeout', 'clearTimeout', `return { ${method[1]} }`)(
        swallowFreshTap, 4000, (run) => timers.push(run), (id) => { if (id) timers[id - 1] = () => {}; },
    );
    let fresh = true;
    const page = {
        controls: { isFresh: () => fresh }, changedValue: 'The list has just changed',
        hasSaidTarget: true, saidTarget: { textContent: 'Gus is in.' }, hasChangedTarget: true, changedTarget: { hidden: true },
    };
    const button = { closest: () => button };
    const tap = () => ignoreFresh.call(page, { target: button, detail: 1, preventDefault() {}, stopImmediatePropagation() {} });

    tap();
    if (page.changedTarget.hidden || page.saidTarget.textContent !== page.changedValue) return 'an ignored tap said nothing';
    timers.at(-1)();
    if (!page.changedTarget.hidden) return 'the words never go';
    tap();
    fresh = false;
    tap();
    if (!page.changedTarget.hidden) return 'the words stayed over a tap that worked';

    return null;
});

await scenario('the waiting line is said again only when its number changed', async () => {
    const { readFileSync } = await import('node:fs');
    const source = readFileSync(new URL('../assets/controllers/online_venue_waiting_controller.js', import.meta.url), 'utf8');
    const method = /\n    (show\(html\) \{[\s\S]*?\n    \})\n/.exec(source);
    if (method === null) return 'the controller has no show()';

    const { show } = new Function('waitingCountOf', `return { ${method[1]} }`)(waitingCountOf);
    const line = (count, apostrophe) => `<span class="mng-waiting" data-venue-waiting-now="${count}">${count} personne attend à l${apostrophe}entrée</span>`;
    let html = line(1, "'");
    let writes = 0;
    const page = { textTarget: { get innerHTML() { return html; }, set innerHTML(value) { writes += 1; html = value; } } };

    show.call(page, line(1, '&#039;'));
    if (writes !== 0) return 'the same number was written again';
    show.call(page, line(12, '&#039;'));
    if (writes !== 1 || !html.includes('12 personne')) return 'a new number was not shown';
    show.call(page, '<p>Something else</p>');
    if (writes !== 1) return 'an answer without the number replaced the line';

    return null;
});

process.stdout.write(JSON.stringify(results));
