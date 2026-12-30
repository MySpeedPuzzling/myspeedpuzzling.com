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
    const { holdRow, installHeldRow } = await import('/assets/held_row.js');
    const { installKeptRows } = await import('/assets/kept_rows.js');
    const { installStayInPlace } = await import('/assets/stay_in_place.js');
    const { RowsInSteps } = await import('/assets/rows_in_steps.js');
    const { session } = await import('@hotwired/turbo');
    const TOTAL = 1000;
    const idOf = (number) => `01a00000-0000-7000-8000-${String(number).padStart(12, '0')}`;
    const numberOf = ({ dataset }) => Number((dataset.puzzleId ?? dataset.boxId).slice(-12));
    const nameOf = (number) => `puzzle ${String(TOTAL - number).padStart(4, '0')}`;
    // Rows are not equally high, and a guess of the ones that were never here is wrong
    const usual = (number) => 90 + number * 37 % 80;
    let heightOf = usual;
    const row = (number) => `<div class="item" id="library-collection-${idOf(number)}" data-puzzle-id="${idOf(number)}" data-collection-filter-target="item" data-search="${nameOf(number)}" data-name="${nameOf(number)}" data-pieces-count="500" style="height:${heightOf(number)}px"><a href="#" class="puzzle-row-name">${number} ${nameOf(number)}</a></div>`;
    const all = Array.from({ length: TOTAL }, (_, index) => index + 1);
    const pause = (time) => new Promise((resolve) => { setTimeout(resolve, time); });
    const frames = async (count) => { for (let i = 0; i < count; i++) await new Promise((resolve) => { requestAnimationFrame(resolve); }); };

    // What the server has now: another device may have changed it. And how it answers
    let onServer = all;
    let server = {};
    // Boxes by their number: { 5001: [700, 701, 702] }
    let boxes = {};
    const boxCard = (number) => `<div class="item" data-box-id="${idOf(number)}" data-collection-filter-target="box" data-box-puzzles='${JSON.stringify(boxes[number].map(idOf))}' data-name="box" data-search="box" style="height:150px"><button type="button" class="collection-box-toggle" aria-expanded="false">Show one by one</button></div>`;

    window.fetch = async (address) => {
        const url = new URL(address, location.href);
        const [ids, inBoxes] = ['ids', 'boxes'].map((name) => (url.searchParams.get(name) ?? '').split(',').filter(Boolean));
        await pause(server.wait ?? 40);

        return {
            ok: !server.fails, status: server.fails ? 500 : 200, redirected: false,
            json: async () => ({
                v: 1, ids: onServer.map(idOf), names: onServer.map(nameOf), search: onServer.map((number) => `${nameOf(number)}\n`), pieces: onServer.map(() => 500), brands: [['Trefl', 'trefl']],
                brand: onServer.map(() => 0), eans: onServer.map(() => ''), artists: [], by: onServer.map(() => 0),
                boxes: Object.entries(boxes).map(([number, puzzles]) => [idOf(number), 'box', 'box\n', puzzles.map((one) => onServer.indexOf(one))]),
            }),
            text: async () => ids.map((id) => Number(id.slice(-12))).filter((number) => onServer.includes(number)).map(row).join('') + inBoxes.map((id) => boxCard(Number(id.slice(-12)))).join(''),
        };
    };

    const part = (name) => document.querySelector(`[data-part="${name}"]`);

    /** What collection_filter_controller.js is to the list */
    const list = (element) => ({
        element, word: '', sortBy: localStorage.getItem('order') ?? '', sortKeyValue: 'order', sortsBoxesApart: false,
        // A filter: every so many rows. It is in the address, so Back has it again
        every: Number(new URLSearchParams(location.search).get('every') ?? 1),
        isSearched() { return this.word !== ''; },
        isAnythingChosen() { return this.word !== '' || this.sortBy !== '' || this.every !== 1; },
        criteria() { return `${this.word} ${this.sortBy} ${this.every}`; },
        get openBoxes() { return new Set((element.dataset.openBoxes ?? '').split(' ').filter(Boolean)); },
        boxIsOpen(id, open) { element.dataset.openBoxes = open ? id : ''; },
        asksForOrder() {}, standsInOrderOfPage() {}, showChosen() {}, writeLent() {},
        listIsKnown() { this.apply(); },
        apply() {
            this.far.rows().forEach((record) => { record.hidden = !record.data.search.includes(this.word) || Number(record.id.slice(-12)) % this.every !== 0; });

            return this.far.show();
        },
    });

    let it;
    const open = async () => {
        it?.far.leave();
        sessionStorage.clear();
        localStorage.clear();
        history.replaceState(history.state, '', location.pathname);
        window.scrollTo(0, 0);
        await draw();
        await still();
    };
    // The page as it comes from the server
    let foot = 1200;
    let filters = 200;
    let head = '';
    let openBoxes = '';
    let isBig = true;
    const write = (count, around = null) => {
        document.body.innerHTML = `${head}<header style="height:300px">Head</header><p data-part="late" hidden style="height:140px;margin:0">Late</p>
            <main data-controller="collection-filter" data-open-boxes="${openBoxes}"${isBig ? ' data-collection-filter-data-url-value="/data.json"' : ''}><div data-part="filters" style="height:${filters}px">Filters</div>
            <div><div data-part="rows"${around === null ? '' : ' data-around-place'}>${(around ?? onServer.slice(0, count)).map(row).join('')}</div>
            <div data-part="waits" hidden>Waits</div><p data-part="outOfDate" hidden></p>
            <div data-part="end" data-step='{"message":"Show %count% more","locale":"en"}' data-count="%shown% of %total%" data-all-came="All" style="height:150px">
                <a href="?part=2"><span data-show-more-label></span><span class="d-none" data-show-more-wheel></span></a><span data-show-more-count></span><button type="button" data-show-more-all>Show all</button></div></div></main>
            <footer data-part="foot" style="height:${foot}px">Foot</footer>`;
    };
    const draw = async (around = null) => {
        write(50, around);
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
    installKeptRows(session, window);
    installHeldRow();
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
        const newBody = document.createElement('body');
        newBody.innerHTML = '<main data-controller="collection-filter"></main>';
        say('turbo:before-render', { newBody });
        openBoxes = newBody.firstChild.dataset.openBoxes ?? '';
        const drawn = drawAgain();
        await frames(2);
        say('turbo:load', {});
        session.navigator.currentVisit = null;
        await drawn;
        await still();
    };
    /** Away and Back: the row stands at its place from the first picture on, whatever happened to the list meanwhile */
    const goBack = async (what, number, { meanwhile = () => {}, instead = number, asks = true, top = topOf(number), isShorter = false } = {}) => {
        const { scrollY: place } = window;
        say('turbo:load', {});
        say('turbo:visit', { action: 'advance', url: '/away' });
        it.far.leave();
        document.body.innerHTML = '';
        await frames(2);
        meanwhile();
        session.navigator.currentVisit = { action: 'restore', restorationIdentifier: session.restorationIdentifier, location: new URL(location.href) };
        const headers = {};
        document.documentElement.dispatchEvent(Object.assign(new Event('turbo:before-fetch-request', { bubbles: true }), { detail: { fetchOptions: { headers } } }));
        const asked = JSON.parse(decodeURIComponent(headers['X-Kept-Rows'] ?? '[]'))[0];
        if ((asked !== undefined) !== asks) throw new Error(`${what}: ${asks ? 'nothing' : 'rows'} asked for`);
        const around = asked?.ids.split('.').map((id) => Number(id.slice(-12))) ?? [];
        if (around.length > 50) throw new Error(`${what}: ${around.length} rows asked for`);
        const there = around.filter((one) => onServer.includes(one));
        const drawn = draw(there.length > 0 ? there : null);
        window.scrollTo(0, place);
        say('turbo:load', {});
        session.navigator.currentVisit = null;
        let over = false;
        const done = drawn.then(still).finally(() => { over = true; });

        for (let frame = 0; asks && !over; frame++) {
            await frames(1);
            // The page ends above the old place: where the first picture has the row
            if (isShorter && frame === 0) top = topOf(instead);
            stands(top, `${what}, picture ${frame}`, instead);
            // No hole on the screen between the rows
            const seen = cards().map((card) => card.getBoundingClientRect()).filter(({ bottom, top: at }) => bottom > 0 && at < window.innerHeight);
            const hole = seen.findIndex(({ top: at }, index) => index > 0 && Math.abs(at - seen[index - 1].bottom) > 2);
            if (hole !== -1) throw new Error(`${what}, picture ${frame}: a hole after ${Math.round(seen[hole - 1].bottom)}`);
        }

        await done;
        stands(top, what, instead);
        const ids = cards().map(numberOf);
        if (new Set(ids).size !== ids.length) throw new Error(`${what}: a row twice`);
        if (part('rows').style.paddingTop !== '' || 'aroundPlace' in part('rows').dataset) throw new Error(`${what}: the room above is still there`);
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
    const tap = (number) => cards().find((card) => numberOf(card) === number).dispatchEvent(new MouseEvent('click', { bubbles: true }));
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
        async backToTheRow() {
            await more(Infinity);
            await toRow(700);
            await goBack('Back', 700);
            const top = topOf(700);
            for (let i = 0; i < 6; i++) await goBack(`Back once more, ${i}`, 700, { top });
            server = { wait: 700 };
            await goBack('Back, the list is slow', 700);
            await toRow(20);
            server = {};
            await goBack('Back to the first rows, which come anyway', 20, { asks: false });
        },
        async backInAnotherOrder() {
            localStorage.setItem('order', 'name');
            it.sortBy = 'name';
            await it.apply();
            await more(Infinity);
            await still();
            window.scrollBy(0, 40000);
            await still();
            await goBack('Back in a remembered order', numberOf(atTop()));
            await goBack('Another order was chosen since', numberOf(atTop()), { asks: false, meanwhile: () => { localStorage.removeItem('order'); } }).catch(({ message }) => { if (!/it is gone/.test(message)) throw new Error(message); });
        },
        async backToAChangedList() {
            for (const [what, change, instead] of [
                ['a row above is gone', () => all.filter((number) => number !== 695), 700],
                ['the row is gone', () => all.filter((number) => number !== 700), 701],
                ['it and all after it are gone', () => all.filter((number) => number < 700), 699],
                ['another order, new rows in the middle', () => [...all.slice(500), ...all.slice(0, 500)].filter((number) => number % 9 !== 4), 700],
                ['rows between came from elsewhere', () => [...all.slice(0, 697), 30, ...all.slice(697)].filter((number, index) => number !== 30 || index > 100), 700],
            ]) {
                await open();
                await more(Infinity);
                await toRow(700);
                await goBack(what, 700, { meanwhile: () => { onServer = change(); server = { wait: 200 }; }, instead });
                onServer = all;
                server = {};
            }
        },
        async backWithoutTheList() {
            await more(Infinity);
            await toRow(700);
            const before = topOf(700);
            server = { wait: 100 };
            const back = goBack('Back, the list does not come', 700, { meanwhile: () => { server.fails = true; } });
            back.catch(() => {});
            while (it.far.state !== 'failed') await pause(10);
            await frames(2);
            stands(before, 'The rows stay', 700);
            if (it.far.state !== 'failed' || part('end').hidden) throw new Error('no link to the page from its start');
            if (part('end').querySelector('a').getAttribute('href') !== location.pathname + location.search) throw new Error('the link goes on from other rows');
            server = {};
            it.far.again();
            await back;
            stands(before, 'After "Try again"', 700);
        },
        // The button stands below these rows: who scrolled to it stays there, and who scrolled up to the first of them does too
        async triedAgainFromAnotherRow() {
            for (const by of [900, -100000]) {
                await open();
                await more(Infinity);
                await toRow(700);
                server = { wait: 100 };
                goBack('Back', 700, { meanwhile: () => { server.fails = true; } }).catch(() => {});
                await pause(10);
                while (it.far.state !== 'failed') await pause(10);
                await frames(2);
                window.dispatchEvent(new Event('wheel'));
                window.scrollBy(0, by);
                await frames(3);
                const number = numberOf(atTop());
                const before = topOf(number);
                server = { wait: 300 };
                it.far.again();
                for (let frame = 0; !it.far.known; frame++) {
                    await frames(1);
                    stands(before, `Scrolled by ${by}, picture ${frame}`, number);
                }
                await still();
                stands(before, `Scrolled by ${by}`, number);
                server = {};
            }
        },
        // Whoever scrolls on among the rows that are there stays where they are when the list comes
        async scrolledWhileTheListComes() {
            // A scroll bar that is dragged fires nothing but the scroll itself
            for (const hand of ['wheel', null]) {
                await open();
                await more(Infinity);
                await toRow(700);
                server = { wait: 1200 };
                const old = it;
                const back = goBack('Back', 700).catch(({ message }) => { if (!/row 700/.test(message)) throw new Error(message); });
                while (it === old || it.far.state !== 'asking') await pause(10);
                await pause(500);
                if (hand !== null) window.dispatchEvent(new Event(hand));
                window.scrollBy(0, 400);
                await frames(3);
                const number = numberOf(atTop());
                const before = topOf(number);
                if (number === 700) throw new Error(`${hand}: taken back to the old row at once`);
                await back;
                while (!it.far.known) await pause(10);
                await still();
                stands(before, `Scrolled on while the list was on its way (${hand})`, number);
                server = {};
            }
        },
        // The page still glides when it comes back: nobody touches it, and it moves with every picture. It goes on as it goes, and
        // the list comes under it: no picture elsewhere, no pulling back
        async backWhileThePageGlides() {
            // In the second half the rows on the way back are lower than those the list was measured by
            for (const [wait, low] of [[20], [200], [600], [20, 60], [200, 60], [600, 60]]) {
                heightOf = (number) => (low !== undefined && number > 640 && number < 760 ? low + number % 7 : usual(number));
                await open();
                await more(Infinity);
                await toRow(700, 300);
                server = { wait };
                const old = it;
                goBack('Back', 700).catch(() => {});
                while (it === old || it.far.state !== 'asking') await pause(1);
                await frames(4);
                const wrong = [];
                for (let frame = 0; frame < 90; frame++) {
                    const number = numberOf(atTop());
                    const before = topOf(number);
                    window.scrollBy({ top: 12, behavior: 'instant' });
                    await frames(1);
                    const went = topOf(number) === null ? null : Math.round(before - topOf(number));
                    if (went === null || Math.abs(went - 12) > 3) wrong.push(`${frame}: ${went}`);
                }
                await still();
                if (wrong.length > 0) throw new Error(`the list after ${wait} ms${low === undefined ? '' : ', lower rows'}, pictures that went another way: ${wrong.join(', ')}`);
                server = {};
            }
        },
        // One hard swipe right after Back, the list on its way for long: it comes while the page glides, after that, or once somebody is
        // past the rows that came with the page. The room above takes what was guessed wrong. A script that moves the page there and
        // back again leaves an iPhone at the wrong end: of two moves in one step it does only the first, and a glide shows both
        async swipedWhileTheListComes() {
            const really = window.scrollBy.bind(window);
            const swipe = 'swipe';

            for (const [far, lasts] of [[1600, 500], [1600, 5000], [6000, 3000]]) {
                const name = `${far} px in ${lasts} ms`;
                await open();
                await more(Infinity);
                await toRow(700, 300);
                server = { wait: 1200 };
                const old = it;
                goBack('Back', 700).catch(() => {});
                while (it === old || it.far.state !== 'asking') await pause(1);
                await pause(300);
                window.dispatchEvent(new Event('touchstart'));
                window.dispatchEvent(new Event('touchend'));

                const moved = [];
                const wrong = [];
                window.scrollBy = (how) => {
                    if (how.behavior !== swipe) moved.push({ by: Math.round(how.top), glides });
                    really({ ...how, behavior: 'instant' });
                };
                const begins = performance.now();
                let glides = true;
                let done = 0;
                let before = null;

                while (done < far || it.far.state === 'asking' || performance.now() - begins < 3500) {
                    const part = Math.min(1, (performance.now() - begins) / lasts);
                    const way = far * (1 - (1 - part) ** 3);
                    const by = way - done;
                    if (part < 1) window.scrollBy({ top: by, behavior: swipe });
                    // Its last pixels are too slow to be told from standing
                    glides = far - way > 20;
                    done = way;
                    const [seen] = cards().filter((card) => card.getBoundingClientRect().bottom > 0 && card.getBoundingClientRect().top < window.innerHeight);
                    // Only what was there in the picture before can have gone another way
                    const at = before === null ? null : topOf(before.number);
                    if (before !== null && at === null) wrong.push(`${before.number} gone`);
                    if (at !== null && Math.abs(before.top - at - (part < 1 ? by : 0)) > 3) wrong.push(`${before.number} by ${Math.round(at - before.top)}`);
                    await frames(1);
                    before = seen?.isConnected ? { number: numberOf(seen), top: topOf(numberOf(seen)) } : null;
                }

                await still();
                window.scrollBy = really;
                server = {};
                if (wrong.length > 0) throw new Error(`${name}, rows that went another way: ${wrong.slice(0, 5).join(', ')}`);
                if (moved.some(({ glides: then }) => then)) throw new Error(`${name}, moved by a script while it glides: ${JSON.stringify(moved)}`);
                // Standing, the guessed room above may get its real height: one small step, never there and back
                if (moved.length > 1 || moved.some(({ by }) => Math.abs(by) > 3000)) throw new Error(`${name}, moved by a script: ${JSON.stringify(moved)}`);
                if (atTop() === undefined) throw new Error(`${name}: no rows`);
            }
        },
        // A finger that rests on the screen scrolls nothing, and a glide goes on while the page is busy: in neither is the page still
        async heldOrBusyWhileTheListComes() {
            const really = window.scrollBy.bind(window);

            for (const [name, far, isHeld] of [['held', 300, true], ['held, its row is gone', 6000, true], ['busy', 2500, false]]) {
                await open();
                await more(Infinity);
                await toRow(700, 300);
                server = { wait: 700 };
                const old = it;
                goBack('Back', 700).catch(() => {});
                while (it === old || it.far.state !== 'asking') await pause(1);
                await pause(200);

                const { far: list } = it;
                const touched = atTop();
                let moved = [];
                window.scrollBy = (how) => {
                    if (how.behavior !== 'hand') moved.push(Math.round(how.top));
                    really({ ...how, behavior: 'instant' });
                };
                touched.dispatchEvent(new Event('touchstart', { bubbles: true }));

                if (!isHeld) touched.dispatchEvent(new Event('touchend', { bubbles: true }));

                const steps = isHeld ? 20 : 150;
                const unheard = (event) => event.stopPropagation();
                for (let step = 0; step < steps; step++) {
                    window.scrollBy({ top: far / steps, behavior: 'hand' });
                    await frames(1);

                    if (isHeld) continue;

                    // The page is busy, several times, also after the rows came. And it scrolls on for longer than STANDS_STILL unheard
                    if (step % 50 === 24) for (const begins = performance.now(); performance.now() - begins < 300;);
                    if (step % 50 === 25) document.addEventListener('scroll', unheard);
                    if (step % 50 === 45) document.removeEventListener('scroll', unheard);
                }

                if (isHeld) {
                    while (!list.known || list.window.records.length === 0 || part('rows').getAttribute('aria-busy') === 'true') await pause(20);
                    await pause(800);
                    if (far === 6000 && touched.isConnected) throw new Error(`${name}: the row that was touched is still there`);
                }

                if (!list.known) throw new Error(`${name}: the list came too late for this test`);
                if (moved.length > 0) throw new Error(`${name}: moved by a script: ${moved}`);

                const number = numberOf(atTop());
                const before = topOf(number);
                if (isHeld) touched.dispatchEvent(new Event('touchend', { bubbles: true }));
                await still();
                window.scrollBy = really;
                server = {};
                stands(before, name, number);
                if (moved.length > 1) throw new Error(`${name}: moved more than once: ${moved}`);
                if (list.window.moves) throw new Error(`${name}: never stands again`);
            }
        },
        async backAfterShowMore() {
            await more(100);
            await more(150);
            await toRow(130);
            await goBack('Back after "Show more" twice', 130);
        },
        // 25 rows are left, somebody stands at the last ones, and one of them goes on another device: the page is shorter than before
        async backToTheEndOfAShortList() {
            for (const gone of [1000, 960, 920]) {
                await open();
                history.replaceState(history.state, '', '?every=40');
                it.every = 40;
                await it.apply();
                await still();
                foot = 20;
                part('foot').style.height = '20px';
                window.scrollTo(0, document.documentElement.scrollHeight);
                await still();
                const last = numberOf(atTop());
                await goBack(`${gone} is gone, ${last} at the edge`, last, { meanwhile: () => { onServer = all.filter((number) => number !== gone); }, instead: last === gone ? last + 40 : last, isShorter: true });
                if (atTop() === undefined || part('foot').getBoundingClientRect().bottom > window.innerHeight + 2) throw new Error('not at the end of the page');
                foot = 1200;
                onServer = all;
            }
        },
        async backToAFilteredList() {
            history.replaceState(history.state, '', '?every=3');
            it.every = 3;
            await it.apply();
            await more(Infinity);
            window.scrollBy(0, 20000);
            await still();
            await goBack('Back to a filtered list', numberOf(atTop()));
            if (cards().some((card) => numberOf(card) % 3 !== 0)) throw new Error('a row the filter hides');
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
        // Lent or returned from the row in the middle of the screen: that one stays, whatever comes, goes or grows above it
        async loanHoldsItsRow() {
            for (const [what, number, top, change] of [
                ['a choice more above a list that begins on the screen', 2, 480, () => { filters = 242; }],
                ['a choice more above a list far down', 700, 400, () => { filters = 242; }],
                ['a row above it is gone', 700, 400, () => { onServer = all.filter((one) => one !== 698); }],
            ]) {
                await open();
                await more(Infinity);
                if (number > 50) await toRow(number, top);
                tap(number);
                const before = topOf(number);
                await loadAgain(change);
                stands(before, what, number);
                [onServer, filters] = [all, 200];
            }
        },
        async loanKeepsTheBoxOpen() {
            for (const [open700, number] of [[true, 701], [false, 5001]]) {
                openBoxes = '';
                await open();
                boxes = { 5001: [700, 701, 702] };
                await draw();
                await more(Infinity);
                await toRow(699, 100);
                if (open700) {
                    it.far.toggleBox({ currentTarget: cards().find((card) => numberOf(card) === 5001).querySelector('button') });
                    await still();
                }
                tap(number);
                const before = topOf(number);
                await loadAgain(() => { filters = 242; });
                stands(before, `The box ${open700 ? 'open' : 'closed'}`, number);
                const box = cards().find((card) => numberOf(card) === 5001);
                if (box.classList.contains('is-open') !== open700 || (box.querySelector('button').getAttribute('aria-expanded') === 'true') !== open700) throw new Error('the box did not stay as it was');
                filters = 200;
            }
        },
        // The rest of the box was lent or added: its puzzle is in the closed box now, and that is not to stand behind the head
        async loanMakesABox() {
            head = '<header class="sticky-top" style="position:fixed;top:0;height:80px;width:100%">Bar</header>';
            for (const [top, expected] of [[300, 300], [10, 80]]) {
                await open();
                boxes = {};
                await draw();
                await more(Infinity);
                await toRow(701, top);
                tap(701);
                await loadAgain(() => { boxes = { 5001: [700, 701, 702] }; });
                stands(expected, `Its box, from ${top}`, 5001);
            }
        },
        // A list with every row in the page
        async loanInAShortList() {
            const box = { 5001: [70, 71, 72] };
            const drawShort = async () => {
                write(150);
                document.body.insertAdjacentHTML('beforeend', '<style>.collection-in-box { display: none }</style>');
                Object.entries(boxes).forEach(([number, puzzles]) => {
                    part('rows').children[puzzles[0] - 1].insertAdjacentHTML('beforebegin', boxCard(number));
                    puzzles.forEach((one) => document.getElementById(`library-collection-${idOf(one)}`).classList.add('collection-in-box'));
                });
                await frames(1);
            };
            it.far.leave();
            isBig = false;
            head = '<header class="sticky-top" style="position:fixed;top:0;height:80px;width:100%">Bar</header>';
            for (const [what, number, top, change, instead = number, expected = top] of [
                ['a choice more, the list begins on the screen', 2, null, () => { filters = 242; }],
                ['a choice more, far down', 71, 400, () => { filters = 242; }],
                ['a choice less', 71, 400, () => { filters = 158; }],
                ['the row is gone: the next one stays', 71, 400, () => { onServer = all.filter((one) => one !== 71); }, 72, null],
                ['it is in a box now', 71, 400, () => { boxes = box; }, 5001],
                ['it is in a box now, and stood behind the head', 71, 20, () => { boxes = box; }, 5001, 80],
            ]) {
                [onServer, boxes, filters] = [all, {}, 200];
                await drawShort();
                window.scrollTo(0, 0);
                if (top !== null) window.scrollBy(0, topOf(number) - top);
                await frames(2);
                tap(number);
                const before = expected ?? topOf(instead);
                await loadAgain(change, drawShort);
                stands(before, what, instead);
            }
        },
        // One card is drawn anew in the page, and the filters above get a choice more: nothing is loaded
        async choiceMoreHoldsTheRow() {
            const grows = (height) => () => { part('filters').style.height = `${height}px`; };
            for (const [what, place, number] of [['at the top', 0, 1], ['a little down', 100, 2], ['the list begins above', 1500, 12]]) {
                await open();
                window.scrollTo(0, place);
                await frames(2);
                tap(number);
                await keeps(`A choice more, ${what}`, () => holdRow(it.element, grows(242)));
                await still();
                if (place > 0) await keeps(`A choice less, ${what}`, () => holdRow(it.element, grows(200)));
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
        // assets/styles/_reduced-motion.scss: every change of a style is a transition, over a moment later. The page
        // answered nothing any more, and Back ended elsewhere
        async withLessMotion() {
            const less = document.createElement('style');
            // The page around the list and the rows are this test's own
            less.textContent = '* { transition-duration: .01ms !important; } .item, [data-part="late"] { transition-property: none; }';
            document.head.append(less);
            try {
                await more(Infinity);
                for (let i = 0; i < 30; i++) { window.scrollBy(0, 700); await frames(4); }
                await still();
                await toRow(400);
                window.scrollBy(0, 3);
                await frames(2);
                await keeps('Something above comes late while the page moves, with less motion', late);
                await toRow(700);
                await goBack('Back, with less motion', 700);
            } finally {
                less.remove();
            }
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
            onServer = all;
            server = {};
            [boxes, filters, head, openBoxes, isBig, foot] = [{}, 200, '', '', true, 1200];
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
