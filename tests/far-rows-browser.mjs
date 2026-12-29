// What stands still while a big list grows (assets/far_rows.js, assets/rows_window.js), measured by a real browser: jsdom
// (tests/far-rows-harness.mjs) lays nothing out and has no scroll anchoring - Chrome moves the page by itself when something above
// what it holds on to gets another height. The scripts are the real ones, unbundled; the server and the page around the list are
// played here. CI runs it for pull requests that touch them (.github/workflows/far-rows-browser.yml).
//
// By hand: node tests/far-rows-browser.mjs [scenario ...]   Prints {scenario: "ok" | error} and fails on any error. SERVE=1 keeps the
// page open at the address it prints, for another browser: await run('showAll')
// ASSETS=<folder>: the scripts of another version.
//
// Chrome by --remote-debugging-pipe: no package, no port.

import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ASSETS = path.resolve(process.env.ASSETS ?? path.join(ROOT, 'assets'));
const CHROME = [process.env.CHROME_PATH, '/usr/bin/google-chrome', '/usr/bin/chromium', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome']
    .find((file) => file && existsSync(file));

// ---- What runs in the page

const inThePage = async () => {
    const { FarRows } = await import('/assets/far_rows.js');
    const { putBack, takeOff } = await import('/assets/taken_off.js');
    const { leaveTogether } = await import('/assets/after_window.js');
    const { installStayInPlace } = await import('/assets/stay_in_place.js');
    const { RowsInSteps } = await import('/assets/rows_in_steps.js');
    const { session } = await import('@hotwired/turbo');
    const TOTAL = 1000;
    const idOf = (number) => `01a00000-0000-7000-8000-${String(number).padStart(12, '0')}`;
    const numberOf = (card) => Number(card.dataset.puzzleId.slice(-12));
    const nameOf = (number) => `puzzle ${String(TOTAL - number).padStart(4, '0')}`;
    // Rows are not equally high, and a guess of the ones that were never here is wrong
    const usual = (number) => 90 + number * 37 % 80;
    let heightOf = usual;
    const row = (number) => `<div class="item" id="library-collection-${idOf(number)}" data-puzzle-id="${idOf(number)}" data-search="${nameOf(number)}" data-name="${nameOf(number)}" data-pieces-count="500" style="height:${heightOf(number)}px"><a href="#" class="puzzle-row-name">${number} ${nameOf(number)}</a></div>`;
    const all = Array.from({ length: TOTAL }, (_, index) => index + 1);
    const pause = (time) => new Promise((resolve) => { setTimeout(resolve, time); });
    const frames = async (count) => { for (let i = 0; i < count; i++) await new Promise((resolve) => { requestAnimationFrame(resolve); }); };

    window.fetch = async (address) => {
        const url = new URL(address, location.href);
        const ids = (url.searchParams.get('ids') ?? '').split(',').filter(Boolean);
        await pause(40);

        return {
            ok: true, status: 200, redirected: false,
            json: async () => ({
                v: 1, ids: all.map(idOf), names: all.map(nameOf), search: all.map((number) => `${nameOf(number)}\n`), pieces: all.map(() => 500), brands: [['Trefl', 'trefl']],
                brand: all.map(() => 0), eans: all.map(() => ''), artists: [], by: all.map(() => 0), boxes: [],
            }),
            text: async () => ids.map((id) => row(Number(id.slice(-12)))).join(''),
        };
    };

    const part = (name) => document.querySelector(`[data-part="${name}"]`);

    /** What collection_filter_controller.js is to the list */
    const list = (element) => ({
        element, word: '', sortBy: '', sortsBoxesApart: false,
        isSearched() { return this.word !== ''; },
        isAnythingChosen() { return this.word !== '' || this.sortBy !== ''; },
        criteria() { return `${this.word} ${this.sortBy}`; },
        asksForOrder() {}, standsInOrderOfPage() {}, showChosen() {}, writeLent() {},
        listIsKnown() { this.apply(); },
        apply() {
            this.far.rows().forEach((record) => { record.hidden = !record.data.search.includes(this.word); });

            return this.far.show();
        },
    });

    let it;
    const open = async () => {
        it?.far.leave();
        sessionStorage.clear();
        localStorage.clear();
        window.scrollTo(0, 0);
        await draw();
        await still();
    };
    // The page as it comes from the server
    const write = (count) => {
        document.body.innerHTML = `<header style="height:300px">Head</header><p data-part="late" hidden style="height:140px;margin:0">Late</p>
            <main><div data-part="filters" style="height:200px">Filters</div>
            <div><div data-part="rows">${all.slice(0, count).map(row).join('')}</div>
            <div data-part="waits" hidden>Waits</div><p data-part="outOfDate" hidden></p>
            <div data-part="end" data-step='{"message":"Show %count% more","locale":"en"}' data-count="%shown% of %total%" data-all-came="All" style="height:150px">
                <a href="?part=2"><span data-show-more-label></span><span class="d-none" data-show-more-wheel></span></a><span data-show-more-count></span><button type="button" data-show-more-all>Show all</button></div></div></main>
            <footer data-part="foot" style="height:1200px">Foot</footer>`;
    };
    const draw = async () => {
        write(50);
        it = list(document.querySelector('main'));
        it.far = new FarRows(it, { rows: part('rows'), end: part('end'), waits: part('waits'), outOfDate: part('outOfDate') }, { data: '/data.json', rows: '/rows' });
        it.far.ask();
        while (!it.far.known) await pause(10);
    };
    // Turbo's own visit, web adapter: a new identifier, the request before `turbo:visit`, the entry written before the page is drawn
    const say = (name, detail) => document.dispatchEvent(Object.assign(new Event(name, { bubbles: true }), { detail }));
    session.history = { get restorationIdentifier() { return session.restorationIdentifier; }, location: new URL(location.href) };
    session.navigator = { currentVisit: null };
    session.refresh = (address, { scroll }) => { session.navigator.currentVisit = { action: 'replace', refresh: { scroll }, restorationIdentifier: `visit-${Math.random()}` }; };
    installStayInPlace(session, window);
    const drawAnew = () => {
        it.far.leave();
        const drawn = draw();
        // A message above the list
        late();

        return drawn;
    };
    /** A save in a window over the list: the page is loaded again under it */
    const loadAgain = async (meanwhile = () => {}, drawAgain = drawAnew) => {
        session.refresh(location.href, { scroll: 'preserve' });
        const { currentVisit: visit } = session.navigator;
        const request = Object.assign(new Event('turbo:before-fetch-request', { bubbles: true }), { detail: { fetchOptions: { headers: {} } } });
        document.documentElement.dispatchEvent(request);
        say('turbo:visit', { action: 'replace', url: location.href });
        await meanwhile();
        session.restorationIdentifier = visit.restorationIdentifier;
        say('turbo:before-render', { newBody: document.body });
        const drawn = drawAgain();
        await frames(2);
        say('turbo:load', {});
        session.navigator.currentVisit = null;
        await drawn;
        await still();
    };
    // As on the page: a click, its rows on their way, what the browser and the script do afterwards
    const still = async () => {
        for (let quiet = 0; quiet < 4;) {
            await pause(30);
            const { filling, window: rows = {}, missing = [] } = it.far;
            quiet = rows.moves || rows.frame || filling || part('rows').getAttribute('aria-busy') === 'true' || missing.length > 0 ? 0 : quiet + 1;
        }
        await frames(4);
    };
    const more = (limit) => it.far.more({ preventDefault() {}, detail: 1, currentTarget: part('end') }, limit);
    const cards = () => [...part('rows').children].filter(({ dataset }) => dataset.emptyPlace === undefined);
    const atTop = () => cards().find((card) => card.getBoundingClientRect().bottom > 0);
    const topOf = (number) => cards().find((card) => numberOf(card) === number)?.getBoundingClientRect().top ?? null;
    const stands = (before, what, number, off = 2) => {
        const now = topOf(number);

        if (now === null || Math.abs(now - before) > off) throw new Error(`${what}: row ${number} stood at ${Math.round(before)}, now ${now === null ? `it is gone, row ${atTop() ? numberOf(atTop()) : 'none'} is there` : Math.round(now)}`);
    };
    /** The same row at the same place of the screen, whatever `change` does */
    const keeps = async (what, change) => {
        const card = atTop();
        const number = numberOf(card);
        const before = card.getBoundingClientRect().top;
        await change();
        await frames(3);
        stands(before, `${what}, at once`, number);
        await still();
        stands(before, what, number);
    };
    const toRow = async (number, top = -30) => {
        for (let i = 0; i < 40; i++) {
            const at = topOf(number);
            if (at !== null && Math.abs(at - top) < 1) break;
            const first = atTop();
            window.scrollBy(0, at !== null ? at - top : (number - numberOf(first ?? cards().at(-1))) * 128);
            await still();
        }
    };
    /** The list ends the page, as in the apps, and its last rows are of another height than the average */
    const endsThePage = async (height) => {
        part('foot').style.height = '20px';
        heightOf = (number) => (number > 850 ? height : usual(number));
        await more(Infinity);
        await still();
    };
    const pageEnd = () => document.documentElement.scrollHeight - document.documentElement.clientHeight;
    const isAtTheEnd = (what) => {
        if (Math.abs(window.scrollY - pageEnd()) > 2) throw new Error(`${what}: the page stands at ${Math.round(window.scrollY)}, its end is ${pageEnd()}`);
    };
    const toTheEnd = async () => {
        for (let i = 0; i < 20 && (window.scrollY < pageEnd() - 1 || i === 0); i++) {
            window.scrollTo(0, pageEnd());
            await still();
        }
    };
    /** From the first row that is seen on, frame by frame: no row on the screen goes anywhere while nobody scrolls */
    const nothingMoves = async (what, until) => {
        let before = new Map();
        let over = false;
        until().then(() => { over = true; });

        for (let last = 0; last < 3; last += over ? 1 : 0) {
            await frames(1);
            const now = new Map(cards().map((card) => [numberOf(card), card.getBoundingClientRect()]).filter(([, { bottom, top }]) => bottom > 0 && top < window.innerHeight).map(([number, { top }]) => [number, top]));
            before.forEach((top, number) => {
                const to = topOf(number);
                if (to !== null && Math.abs(to - top) > 2) throw new Error(`${what}: row ${number} went from ${Math.round(top)} to ${Math.round(to)}`);
            });
            before = now;
        }
    };
    const late = () => { part('late').hidden = false; };
    const search = (word) => { it.word = word; return it.apply(); };

    const scenarios = {
        async showAll() { await toRow(48); await keeps('Show all at the end of the first 50', () => more(Infinity)); },
        async showMore() { await toRow(48); await keeps('Show 50 more at the end of the first 50', () => more(100)); await toRow(98); await keeps('Show 50 more at the end of 100', () => more(150)); },
        // Not one row to be seen: the new ones come where the button stood
        async showAllFromTheButton() {
            const { bottom } = part('rows').getBoundingClientRect();
            window.scrollBy(0, bottom + 5);
            await still();
            const { scrollY } = window;
            await more(Infinity);
            await frames(3);
            if (Math.abs(window.scrollY - scrollY) > 2) throw new Error(`the page went from ${scrollY} to ${window.scrollY}`);
            await still();
            if (Math.abs(numberOf(atTop()) - 51) > 1) throw new Error(`row ${numberOf(atTop())} is there`);
        },
        async lateHeightAbove() { await more(Infinity); await toRow(400); await keeps('Something above the list comes late', late); },
        async lateHeightAboveTheFirstRows() { await toRow(5); await keeps('The same over the first rows', late); },
        // The page stands still for a moment only once nobody scrolls: until then an empty place takes it
        async lateHeightWhileItMoves() {
            await more(Infinity);
            await toRow(400);
            window.scrollBy(0, 3);
            await frames(2);
            await keeps('Something above comes late while the page moves', late);
        },
        async lateHeightWhileRowsAreOnTheirWay() {
            await toRow(48);
            await keeps('Something above comes late after "Show 50 more"', async () => { const done = more(100); await pause(10); late(); await done; });
        },
        async newPartAbove() {
            await more(Infinity);
            await toRow(400);
            await keeps('A new part above the list', () => part('filters').insertAdjacentHTML('afterend', '<div data-part="new" style="height:90px">New</div>'));
            await keeps('It grows', () => { part('new').style.height = '200px'; });
            await keeps('It goes', () => part('new').remove());
        },
        async takenOffAndBack() {
            await more(Infinity);
            for (const [what, number, away] of [['in sight', 403, 0], ['above', 395, 0], ['far above', 403, 200], ['far below', 403, -300]]) {
                await toRow(400);
                const id = `library-collection-${idOf(number)}`;
                await keeps(`Taken off ${what}`, () => { takeOff(id); it.far.changed(); });
                if (away !== 0) await toRow(400 + away);
                await keeps(`Undo ${what}`, () => { document.addEventListener('msp:put-back', () => { it.far.adopt(); it.apply(); }, { once: true }); putBack(id); });
                if (it.far.rows().length !== TOTAL) throw new Error(`${it.far.rows().length} rows after Undo ${what}`);
            }
        },
        async manyGoTogether() {
            await more(Infinity);
            await toRow(400);
            await keeps('Rows above and below go together', () => { leaveTogether([385, 390, 395, 405].map((number) => document.getElementById(`library-collection-${idOf(number)}`))); it.far.changed(); });
        },
        async rowAboveGrows() { await more(Infinity); await toRow(400); await keeps('A row above the screen grows', () => { const card = cards().find((one) => numberOf(one) === 390); card.style.height = '400px'; }); },
        async rowAboveGoes() { await more(Infinity); await toRow(400); await keeps('A row above the screen goes', async () => { cards().find((one) => numberOf(one) === 390).remove(); it.far.changed(); }); },
        async rowBelowGoes() { await more(Infinity); await toRow(400); await keeps('A row below goes', async () => { cards().find((one) => numberOf(one) === 410).remove(); it.far.changed(); }); },
        // Its last rows were never here: when their heights are known the page gets shorter or longer, and at its end the browser
        // moves it back by itself
        async endReachedForTheFirstTime() {
            for (const height of [60, 200]) {
                await open();
                await endsThePage(height);
                for (let i = 0; i < 3; i++) { window.scrollBy(0, 50000); await frames(2); }
                await nothingMoves(`The end, its rows ${height} px high`, still);
                if (topOf(TOTAL) === null) throw new Error('the last row is not here');
                if (height === 60) isAtTheEnd('The end');
            }
        },
        // The empty place takes the difference while the page moves: the browser may have pulled the page back before that
        async endWhileItMoves() {
            await endsThePage(60);
            await toTheEnd();
            window.scrollBy(0, -3);
            await frames(2);
            await keeps('A row above goes at the end while the page moves', async () => { cards().find((one) => numberOf(one) === 970).remove(); it.far.changed(); });
            window.scrollBy(0, 3);
            await frames(2);
            await keeps('A row above gets lower at the end while the page moves', () => { cards().find((one) => numberOf(one) === 971).style.height = '20px'; });
        },
        async changesAtTheEnd() {
            await endsThePage(60);
            late();
            await toTheEnd();
            await keeps('Something above the list goes, at the end', () => { part('late').hidden = true; });
            isAtTheEnd('Something above the list goes');
            await keeps('A row above goes, at the end', async () => { cards().find((one) => numberOf(one) === 970).remove(); it.far.changed(); });
            isAtTheEnd('A row above goes');
            await keeps('Both at once, at the end', async () => { part('filters').style.height = '120px'; cards().find((one) => numberOf(one) === 971).style.height = '20px'; });
            isAtTheEnd('Both at once');
            await keeps('A row above grows, at the end', () => { cards().find((one) => numberOf(one) === 972).style.height = '300px'; });
            await keeps('Something above the list comes, at the end', late);
        },
        async rowsGoTogetherAtTheEnd() {
            await endsThePage(60);
            await toTheEnd();
            await keeps('Rows above go together, at the end', () => { leaveTogether([960, 965, 970].map((number) => document.getElementById(`library-collection-${idOf(number)}`))); it.far.changed(); });
            isAtTheEnd('Rows above go together');
            const id = `library-collection-${idOf(975)}`;
            await keeps('Taken off above, at the end', () => { takeOff(id); it.far.changed(); });
            await keeps('Undo above, at the end', () => { document.addEventListener('msp:put-back', () => { it.far.adopt(); it.apply(); }, { once: true }); putBack(id); });
        },
        // Fewer rows than the screen has room for: the page is not left standing past them, and there is nothing to make up for
        async shortListFromTheEnd() {
            await endsThePage(60);
            await toTheEnd();
            await search('puzzle 012');
            await still();
            if (it.far.rows().filter(({ hidden }) => !hidden).length !== 10) throw new Error('not the ten rows');
            await search('puzzle 0123');
            await still();
            const only = cards()[0].getBoundingClientRect();
            if (cards().length !== 1 || only.top < 0 || only.bottom > window.innerHeight) throw new Error(`the only row stands at ${only.top}`);
            const { scrollY } = window;
            await keeps('Something above a short list goes and comes', async () => { part('filters').hidden = true; await frames(2); part('filters').hidden = false; });
            if (Math.abs(window.scrollY - scrollY) > 2) throw new Error(`the page went from ${scrollY} to ${window.scrollY}`);
            await search('');
            await still();
            if (cards().length < 5) throw new Error('the list did not come back');
        },
        // The first row at the edge: nothing above it but the page's head
        async changesAtTheTop() {
            await more(Infinity);
            await toRow(1, -5);
            await keeps('Something above the list comes, at its first row', late);
            await keeps('It goes again', () => { part('late').hidden = true; });
            await toRow(2, -5);
            await keeps('The first row gets lower', () => { cards()[0].style.height = '40px'; });
        },
        // The list begins on the screen: whatever is chosen, the page stays where it is
        async chosenAtTheTop() {
            await more(Infinity);
            window.scrollTo(0, 260);
            await still();
            for (const [what, change] of [
                ['a search', () => search('puzzle 05')], ['no search', () => search('')], ['an order', () => { it.sortBy = 'name'; return it.apply(); }], ['the first order', () => { it.sortBy = ''; return it.apply(); }],
                ['a search that finds two', () => search('puzzle 012')], ['no search again', () => search('')],
            ]) {
                await change();
                await still();
                if (Math.abs(window.scrollY - 260) > 2) throw new Error(`${what}: the page went from 260 to ${window.scrollY}`);
            }
        },
        // The first row is the first thing to be seen, and another order takes it far away
        async orderWithTheFirstRowAtTheEdge() {
            await more(Infinity);
            window.scrollTo(0, 500);
            await still();
            it.sortBy = 'name';
            await it.apply();
            await still();
            if (Math.abs(window.scrollY - 500) > 2) throw new Error(`the page went from 500 to ${window.scrollY}`);
        },
        // A whole box lent in the window over the list (_refresh_in_place_stream.html.twig)
        async loadedAgainInItsPlace() {
            for (const [what, limit, number] of [['all rows', Infinity, 700], ['150 rows', 150, 130], ['the first 50', null, 30]]) {
                await open();
                if (limit !== null) await more(limit);
                await toRow(number);
                const before = topOf(number);
                await loadAgain();
                stands(before, `Loaded again, ${what}`, number);
                await loadAgain();
                stands(before, `And once more, ${what}`, number);
                const shown = part('end').hidden ? TOTAL : parseInt(part('end').querySelector('[data-show-more-count]').textContent, 10);
                if (shown !== Math.min(limit ?? 50, TOTAL)) throw new Error(`${what}: ${shown} rows afterwards`);
            }
        },
        // A shorter list has all its rows in the page and shows them in steps (rows_in_steps.js): 50 stand there until its script has run
        async loadedAgainWithAllRowsInThePage() {
            let steps;
            const lay = () => steps.lay([...part('rows').children].map((card) => ({ cards: [card], puzzles: 1 })), []);
            const drawShort = async () => {
                write(150);
                document.body.insertAdjacentHTML('beforeend', '<style>.row-waits, .rows-in-steps > :nth-child(n + 51) { display: none }</style>');
                part('rows').classList.add('rows-in-steps');
                await frames(1);
                steps = new RowsInSteps(part('end'));
                part('rows').classList.remove('rows-in-steps');
                lay();
            };
            it.far.leave();
            await drawShort();
            for (const [what, limit, number] of [['100 rows', 100, 90], ['all rows', Infinity, 140]]) {
                steps.raise(limit);
                lay();
                window.scrollBy(0, topOf(number) + 30);
                await frames(2);
                const before = topOf(number);
                await loadAgain(undefined, drawShort);
                stands(before, `Loaded again, ${what}`, number);
            }
        },
        async scrolledOnWhileItLoads() {
            await more(Infinity);
            await toRow(400);
            let before;
            await loadAgain(async () => { await toRow(500); before = topOf(500); });
            stands(before, 'Scrolled on while the page is loaded again', 500);
        },
        // The next page has the same <html>
        async leavesNothingBehind() {
            await toRow(30);
            await more(100);
            it.far.leave();
            await frames(3);
            const { documentElement: root, body } = document;
            if ([root, body].some((one) => getComputedStyle(one).overflowAnchor === 'none')) throw new Error('scroll anchoring stays off');
        },
    };

    window.scenarios = Object.keys(scenarios);
    window.run = async (name) => {
        const errors = [];
        const heard = ({ message, reason }) => errors.push(message ?? String(reason));
        window.addEventListener('error', heard);
        window.addEventListener('unhandledrejection', heard);
        try {
            heightOf = usual;
            await open();
            await scenarios[name]();
        } catch (error) {
            errors.push(error.message);
        }
        window.removeEventListener('error', heard);
        window.removeEventListener('unhandledrejection', heard);

        return errors.join('; ') || 'ok';
    };
};

// ---- The page and the modules

const PAGE = `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>body{margin:0;font:16px sans-serif}[hidden]{display:none!important}.item{box-sizing:border-box;border-bottom:1px solid #ccc}</style>
<script type="importmap">{"imports":{"@hotwired/turbo":"data:text/javascript,export const session = { restorationIdentifier: 'visit-1' };"}}</script></head><body></body>
<script type="module">await (${inThePage})(); window.ready = true;</script></html>`;
const server = createServer((request, response) => {
    const { pathname } = new URL(request.url, 'http://localhost');

    if (pathname === '/') {
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(PAGE);

        return;
    }

    const file = pathname.startsWith('/assets/') ? path.join(ASSETS, path.normalize(pathname.slice('/assets'.length))) : null;

    file !== null && existsSync(file) ? response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(readFileSync(file)) : response.writeHead(404).end();
});
await new Promise((resolve) => { server.listen(0, '127.0.0.1', resolve); });
const ORIGIN = `http://127.0.0.1:${server.address().port}/`;

if (process.env.SERVE) {
    console.log(ORIGIN);
} else {
    if (CHROME === undefined) {
        console.error('No Chrome here (CHROME_PATH)');
        process.exit(2);
    }

    const profile = mkdtempSync(path.join(tmpdir(), 'far-rows-'));
    const chrome = spawn(CHROME, [
        '--headless=new', '--remote-debugging-pipe', '--mute-audio', '--no-first-run', '--hide-scrollbars', '--disable-gpu', '--window-size=390,800',
        '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1', `--user-data-dir=${profile}`, ...(process.env.CI ? ['--no-sandbox'] : []), 'about:blank',
    ], { stdio: ['ignore', 'ignore', 'ignore', 'pipe', 'pipe'] });
    const waiting = new Map();
    let buffer = '';
    let nextId = 0;
    let sessionId;

    chrome.stdio[4].on('data', (chunk) => {
        buffer += chunk;
        const messages = buffer.split('\0');
        buffer = messages.pop();
        messages.map((text) => JSON.parse(text)).filter(({ id }) => id !== undefined).forEach(({ id, error, result }) => {
            const { resolve, reject } = waiting.get(id);
            waiting.delete(id);
            error ? reject(new Error(error.message)) : resolve(result);
        });
    });

    const send = (method, params = {}) => new Promise((resolve, reject) => {
        const id = ++nextId;
        waiting.set(id, { resolve, reject });
        chrome.stdio[3].write(`${JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) })}\0`);
    });
    const evaluate = async (expression) => {
        const { result, exceptionDetails } = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });

        if (exceptionDetails) throw new Error(exceptionDetails.exception?.description ?? exceptionDetails.text);

        return result.value;
    };
    const tooLong = setTimeout(() => { console.error('It takes too long'); chrome.kill(); process.exit(3); }, 240_000);
    const results = {};

    try {
        const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
        ({ sessionId } = await send('Target.attachToTarget', { targetId, flatten: true }));
        await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 800, deviceScaleFactor: 1, mobile: false });
        await send('Page.navigate', { url: ORIGIN });
        for (let i = 0; i < 200 && !await evaluate('window.ready === true'); i++) await new Promise((resolve) => { setTimeout(resolve, 50); });

        for (const name of process.argv.length > 2 ? process.argv.slice(2) : await evaluate('window.scenarios')) {
            results[name] = await evaluate(`window.run(${JSON.stringify(name)})`);
        }
    } catch (error) {
        results.browser = error.message;
    }

    clearTimeout(tooLong);
    const gone = new Promise((resolve) => { chrome.on('exit', resolve); });
    chrome.kill();
    await gone;
    rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    server.close();
    console.log(JSON.stringify(results, null, 2));
    process.exitCode = Object.keys(results).length > 0 && Object.values(results).every((result) => result === 'ok') ? 0 : 1;
}
