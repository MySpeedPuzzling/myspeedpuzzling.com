// Runs the Puzzled story's inline crash guard (templates/puzzled/_crash_guard.html.twig, handed over by
// tests/Controller/Puzzled/PuzzledCrashGuardScriptTest.php exactly as a page rendered it) in a fake browser with a fake
// clock and prints what each scenario ended with as JSON. A `load` is a fresh window over the same storage; a page that
// "dies" is simply never heard of again - no pagehide, no timer.

import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const { script } = JSON.parse(readFileSync(0, 'utf8'));

function browser({ brokenStorage = false } = {}) {
    let clock = 1_800_000_000_000;
    const stores = { localStorage: new Map(), sessionStorage: new Map() };
    const beacons = [];

    const load = ({ visibility = 'visible' } = {}) => {
        const classes = new Set();
        const windowListeners = new Map();
        const documentListeners = new Map();
        const timers = new Map();
        let timerId = 0;
        let reloads = 0;
        const listen = (map) => (type, listener) => map.set(type, [...(map.get(type) ?? []), listener]);
        const unlisten = (map) => (type, listener) => map.set(type, (map.get(type) ?? []).filter((other) => other !== listener));
        const fire = (map, type) => [...(map.get(type) ?? [])].forEach((listener) => listener({ type }));

        const sandbox = {
            JSON, String, parseInt,
            Date: class { getTime() { return clock; } },
            Blob: class { constructor(parts) { this.parts = parts; } },
            navigator: { sendBeacon: (url, blob) => { beacons.push({ url, ...JSON.parse(blob.parts.join('')) }); return true; } },
            location: { pathname: '/en/puzzled/2026', reload: () => { reloads++; } },
            setTimeout: (callback, delay) => { timers.set(++timerId, { callback, at: clock + delay }); return timerId; },
            clearTimeout: (id) => timers.delete(id),
            addEventListener: listen(windowListeners),
            removeEventListener: unlisten(windowListeners),
            document: {
                visibilityState: visibility,
                documentElement: { classList: { add: (...names) => names.forEach((name) => classes.add(name)), remove: (...names) => names.forEach((name) => classes.delete(name)) } },
                addEventListener: listen(documentListeners),
                removeEventListener: unlisten(documentListeners),
            },
        };
        Object.entries(stores).forEach(([name, store]) => Object.defineProperty(sandbox, name, {
            get: () => {
                if (brokenStorage) { throw new Error('SecurityError'); }
                return {
                    getItem: (key) => store.get(key) ?? null,
                    setItem: (key, value) => store.set(key, String(value)),
                    removeItem: (key) => store.delete(key),
                };
            },
        }));
        sandbox.window = sandbox;
        vm.createContext(sandbox);
        const run = () => vm.runInContext(script, sandbox);
        run();

        return {
            look: () => (classes.has('pz-off') ? 'off' : classes.has('pz-calm') ? 'calm' : 'full'),
            run,
            leave: () => fire(windowListeners, 'pagehide'),
            visibility: (state) => { sandbox.document.visibilityState = state; fire(documentListeners, 'visibilitychange'); },
            again: () => { sandbox.mspPuzzledGuard.again(); fire(windowListeners, 'pagehide'); return reloads; },
            wait: (ms) => {
                clock += ms;
                [...timers].forEach(([id, timer]) => { if (timer.at <= clock) { timers.delete(id); timer.callback(); } });
            },
        };
    };

    return { load, beacons, pass: (ms) => { clock += ms; }, quitTheApp: () => stores.sessionStorage.clear() };
}

const did = {};

{
    const b = browser();
    const looks = [];
    let page;
    for (let i = 0; i < 3; i++) {
        page = b.load();
        looks.push(page.look());
        b.pass(1500);
    }
    did.diesAgainAndAgain = looks;
    did.reported = b.beacons;
    did.reloads = page.again();
    page = b.load();
    did.afterTryAgain = page.look();
    page.wait(6000);
    b.pass(1000);
    did.laterThatDay = b.load().look();
    b.pass(90_000_000);
    did.twoDaysLater = b.load().look();
}
{
    const b = browser();
    const page = b.load();
    page.wait(1000);
    page.leave();
    did.reloadedAtOnce = b.load().look();
}
{
    const b = browser();
    const page = b.load();
    page.wait(1000);
    page.visibility('hidden');
    page.visibility('visible');
    did.closedAndOpenedAtOnce = b.load().look();
}
{
    const b = browser();
    const page = b.load();
    page.wait(6000);
    did.diedAfterItSettled = b.load().look();
}
{
    const b = browser();
    b.load();
    b.pass(61_000);
    did.anOldNote = b.load().look();
}
{
    const b = browser();
    b.load();
    b.quitTheApp();
    did.appQuitAndOpened = b.load().look();
}
{
    const b = browser();
    b.load({ visibility: 'hidden' });
    b.pass(1000);
    did.neverShown = b.load().look();
}
{
    const b = browser();
    b.load({ visibility: 'hidden' }).visibility('visible');
    b.pass(1000);
    did.diedOnceShown = b.load().look();
}
{
    const b = browser();
    const page = b.load();
    page.wait(1000);
    page.run();
    did.turboRunsItAgain = page.look();
}
did.withoutStorage = browser({ brokenStorage: true }).load().look();

process.stdout.write(JSON.stringify(did));
