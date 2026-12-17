// Drives assets/online_venue_live.js (the online venue's waiting page and attendance view, docs/features/
// online-competitions/venue.md §3) with a fake clock, fake timers and a fake stream - prints {scenario: "ok"|reason}.
import { FreshControls, HeldList, restoreState, restoreTicks, stateOf, ticksOf, VenueLive, SIGNAL_TYPE } from '../assets/online_venue_live.js';

function world({ visible = true, movesOnAt = Infinity } = {}) {
    const timers = [];
    let now = 0;
    let stream = null;
    let asks = 0;
    const state = { visible };

    const live = new VenueLive({
        hubUrl: 'https://hub.example/.well-known/mercure',
        topic: '/online-venue/check-in/x',
        pollMs: 5000,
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

process.stdout.write(JSON.stringify(results));
