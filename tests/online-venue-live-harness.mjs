// Drives assets/online_venue_live.js (the online venue's waiting page and attendance view, docs/features/
// online-competitions/venue.md §3) with a fake clock, fake timers and a fake stream - prints {scenario: "ok"|reason}.
import { restoreTicks, ticksOf, VenueLive, SIGNAL_TYPE } from '../assets/online_venue_live.js';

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

process.stdout.write(JSON.stringify(results));
