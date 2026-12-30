<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Back and Forward belong to Turbo, on the web too: the page is fetched fresh and shown where it was scrolled. From
 * February to December 2026 app.js answered each with a full page load - every Back started at the top of the page.
 */
final class BackOnTheWebTest extends TestCase
{
    private const string SETUP = <<<'JS'
        import { installBackOnTheWeb } from './assets/back_in_place.js';
        const doc = Object.assign(new EventTarget(), { querySelector: () => null, documentElement: { style: {} } });
        const body = (name) => ({ classList: { contains: (other) => other === name }, querySelector: () => null });
        doc.body = body('');
        const win = { document: doc, location: { href: '/here' }, innerHeight: 800, scrollY: 0, scrollTo(x, y) { this.scrollY = y; } };
        // Turbo's History: start() gives the entry a new identifier
        const history = {
            started: true, restorationIdentifier: 'page', location: '/here', data: {},
            getRestorationDataForIdentifier() { return this.data; },
            stop() { this.started = false; },
            start() { if (!this.started) { this.started = true; this.replace('/here'); } },
            replace(location, identifier = 'new') { this.location = location; this.restorationIdentifier = identifier; },
        };
        installBackOnTheWeb(history, win);

        JS;

    private const string VISITS = <<<'JS'
        let loads = 0;
        let at = '/here';
        Object.defineProperty(win.location, 'href', { get: () => at, set: (to) => { at = to; loads++; } });
        const render = (to) => {
            const event = Object.assign(new Event('turbo:before-render', { cancelable: true }), { detail: { newBody: body(to) } });
            doc.dispatchEvent(event);
            return event.defaultPrevented ? 'held' : 'drawn';
        };
        const visit = (action, from, to, url = '/there') => {
            at = '/here';
            doc.body = body(from);
            doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action, url } }));
            const drawn = render(to);
            return `${action}:${at}:${drawn}`;
        };

        JS;

    /**
     * In place on every page: a full page load would start each of them at the top
     */
    public function testBackIsNeverAFullPageLoad(): void
    {
        self::assertSame('advance:/here:drawn restore:/here:drawn', $this->script(self::VISITS . <<<'JS'
            process.stdout.write([visit('advance', '', ''), visit('restore', '', '')].join(' '));
            JS));
    }

    /**
     * Until after 28 February 2027 (docs/TODO.md "Back on the web") the pages of online events keep the full page load, on the
     * way from them and to them: one load, and nothing drawn (no second page view) before it. A link is left alone; an
     * address with a # loads no page, so Turbo's answer has to be drawn
     */
    public function testBackFromAndToAPageOfAnOnlineEventLoadsThePageInFull(): void
    {
        self::assertSame([
            'link from' => 'advance:/here:drawn',
            'link to' => 'advance:/here:drawn',
            'back from' => 'restore:/there:held',
            'back to' => 'restore:/there:held',
            'between two' => 'restore:/there:held',
            'back to a #' => 'restore:/here:drawn',
            'a form answered after it' => 'drawn',
            'loads' => 3,
        ], json_decode($this->script(self::VISITS . <<<'JS'
            const online = 'links-as-before';
            const seen = {
                'link from': visit('advance', online, ''),
                'link to': visit('advance', '', online),
                'back from': visit('restore', online, ''),
                'back to': visit('restore', '', online),
                'between two': visit('restore', online, online),
                'back to a #': visit('restore', '', online, '/there#list'),
            };
            doc.dispatchEvent(new Event('turbo:load'));
            seen['a form answered after it'] = render(online);
            seen.loads = loads;
            process.stdout.write(JSON.stringify(seen));
            JS), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * back_in_place.js: no slide while Turbo puts the page back, every other scroll glides as before
     */
    public function testBackDoesNotSlideToItsPlace(): void
    {
        self::assertSame('advance: restore:auto replace: restore:auto load:', $this->script(<<<'JS'
            const seen = [];
            for (const action of ['advance', 'restore', 'replace', 'restore']) {
                doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action } }));
                seen.push(`${action}:${doc.documentElement.style.scrollBehavior}`);
            }
            doc.dispatchEvent(new Event('turbo:load'));
            seen.push(`load:${doc.documentElement.style.scrollBehavior}`);
            process.stdout.write(seen.join(' '));
            JS));
    }

    /**
     * The old place is gone when the page comes back more than a screen shorter: the top, never the footer. A link to a page
     * and a page a little shorter are left alone
     */
    public function testAMuchShorterPageStartsAtTheTop(): void
    {
        self::assertSame('0 4400 4400 3724', $this->script(<<<'JS'
            const seen = [];
            for (const [action, y] of [['restore', 9000], ['restore', 5200], ['advance', 9000]]) {
                doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action } }));
                history.data = { scrollPosition: { x: 0, y } };
                win.scrollY = 4400;
                doc.dispatchEvent(new Event('turbo:load'));
                seen.push(win.scrollY);
            }
            // Kept rows, but not all of them: the last one with "Show more" at the bottom of the screen
            doc.querySelector = (selector) => selector === '[data-kept-rows]' ? { querySelector: () => ({ getBoundingClientRect: () => ({ bottom: 100 }) }) } : null;
            history.data = { scrollPosition: { x: 0, y: 9000 } };
            win.scrollY = 4400;
            doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action: 'restore' } }));
            doc.dispatchEvent(new Event('turbo:load'));
            seen.push(win.scrollY);
            process.stdout.write(seen.join(' '));
            JS));
    }

    /**
     * Home's feed comes back with its first cards only: always the top, also when the old place is there by chance. A link
     * scrolls by itself
     */
    public function testHomeStartsAtTheTop(): void
    {
        self::assertStringContainsString('data-back-at-top', (string) file_get_contents(__DIR__ . '/../templates/home_feed/feed.html.twig'));
        self::assertSame('0 700', $this->script(<<<'JS'
            doc.querySelector = (selector) => selector === '[data-back-at-top]' ? {} : null;
            history.data = { scrollPosition: { x: 0, y: 700 } };
            const seen = [];
            for (const action of ['restore', 'advance']) {
                doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action } }));
                win.scrollY = 700;
                doc.dispatchEvent(new Event('turbo:load'));
                seen.push(win.scrollY);
            }
            process.stdout.write(seen.join(' '));
            JS));
    }

    /**
     * A window with its own history entry pauses Turbo's history; started again it would give the page a new identifier,
     * and its place and shown rows were forgotten
     */
    public function testThePageKeepsItsIdentifierOverAWindow(): void
    {
        self::assertSame('page /here', $this->script(<<<'JS'
            history.stop();
            history.start();
            history.start();
            process.stdout.write(`${history.restorationIdentifier} ${history.location}`);
            JS));
    }

    /**
     * kept_rows.js: what a list says on leaving goes with the request of Back to that very entry - never with a link to the
     * same page, a frame on it, another entry or a list that was left as it came (KeptRowsTest has the server's part)
     */
    public function testBackAsksForTheRowsThatWereShown(): void
    {
        $output = $this->script(<<<'JS'
            const { installKeptRows } = await import('./assets/kept_rows.js');
            const kept = new Map();
            const shown = (...lists) => { doc.querySelectorAll = () => lists.map((keptRows) => ({ dataset: { keptRows } })); };
            Object.assign(win, new EventTarget(), { addEventListener: (name, run) => { win[name] = run; }, sessionStorage: { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value), removeItem: (key) => kept.delete(key) } });
            const session = { history, navigator: { currentVisit: null } };
            installKeptRows(session, win);
            const open = (entry) => { history.restorationIdentifier = entry; doc.dispatchEvent(new Event('turbo:load')); };
            // Turbo sends the request before it says `turbo:visit`, and its history stands on the new entry by then
            const visit = (action, entry, target = doc.documentElement) => {
                history.restorationIdentifier = entry;
                session.navigator.currentVisit = { action, restorationIdentifier: entry };
                const headers = {};
                const request = Object.assign(new Event('turbo:before-fetch-request'), { detail: { fetchOptions: { headers } } });
                Object.defineProperty(request, 'target', { value: target });
                doc.dispatchEvent(request);
                doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action } }));
                doc.dispatchEvent(new Event('turbo:load'));
                return decodeURIComponent(headers['X-Kept-Rows'] ?? '-');
            };
            const seen = [];
            open('a');
            shown('{"of":"é"}', '{"of":"b"}');
            seen.push(visit('advance', 'b'));
            shown();
            seen.push(visit('advance', 'a2'), visit('restore', 'b'), visit('restore', 'a', {}), visit('restore', 'a'));
            // Left again as it came: the number is gone
            seen.push(visit('advance', 'c'), visit('restore', 'a'));
            // A full page load away
            shown('{"of":"c"}');
            win.pagehide();
            seen.push(visit('restore', 'a'));
            shown('x'.repeat(5000));
            visit('advance', 'd');
            seen.push(visit('restore', 'a'));
            process.stdout.write(seen.join(' '));
            JS);

        self::assertSame('- - - - [{"of":"é"},{"of":"b"}] - - [{"of":"c"}] -', $output);
    }

    /**
     * A private filter of a list goes the same way: in the header of Back to that entry, kept for this tab alone - never in an
     * address, never with a link to the same page. Taken off, it is forgotten
     */
    public function testAPrivateFilterIsInTheRequestOfBackOnly(): void
    {
        self::assertSame('["-","[{\"collection\":\"none\"}]","-","-",["msp-kept-rows:list"],"/here","/here"]', $this->script(<<<'JS'
            const { installKeptRows } = await import('./assets/kept_rows.js');
            const kept = new Map();
            const forbidden = () => { throw new Error('Kept for longer than this tab'); };
            Object.assign(win, { addEventListener() {}, sessionStorage: { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value), removeItem: (key) => kept.delete(key) }, localStorage: { setItem: forbidden } });
            const session = { history, navigator: { currentVisit: null } };
            installKeptRows(session, win);
            const show = (list) => { doc.querySelectorAll = () => list === null ? [] : [{ dataset: { keptRows: list } }]; };
            const visit = (action, entry) => {
                history.restorationIdentifier = entry;
                session.navigator.currentVisit = { action, restorationIdentifier: entry };
                const headers = {};
                const request = Object.assign(new Event('turbo:before-fetch-request'), { detail: { fetchOptions: { headers } } });
                Object.defineProperty(request, 'target', { value: doc.documentElement });
                doc.dispatchEvent(request);
                doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action } }));
                doc.dispatchEvent(new Event('turbo:load'));
                return decodeURIComponent(headers['X-Kept-Rows'] ?? '-');
            };
            show(null);
            visit('advance', 'list');
            show('{"collection":"none"}');
            const seen = [visit('advance', 'puzzle')];
            const keys = [...kept.keys()];
            show(null);
            seen.push(visit('restore', 'list'));
            // The filter was taken off; then the same page by a link
            seen.push(visit('advance', 'puzzle 2'), visit('restore', 'list'));
            process.stdout.write(JSON.stringify([...seen, keys, win.location.href, history.location]));
            JS));
    }

    /**
     * stay_in_place.js: after a change in a window the page is asked for again with the rows that are shown and stays where it
     * is. A page that came back much shorter goes to the end of its rows, Home to the top, and so does a page with a message
     * that does not float: at the old place nobody would see it. Any other refresh, another request
     * and the pages of online events are left alone. The address a filter wrote is Turbo's before it starts
     */
    public function testAPageRefreshedUnderAWindowStaysInItsPlace(): void
    {
        self::assertSame([
            'stays' => ['/here?search=a', 'page', 'preserve', '[{"of":"results"}]', 900],
            'the same entry for what is remembered' => 'page',
            'opened again after it came' => 900,
            'scrolled on meanwhile' => 1500,
            'shorter' => 4024,
            'home' => 0,
            'a message to read' => 0,
            'a frame' => '-',
            'plain' => ['/here?search=a', 'page', null, '-', 900],
            'online event' => ['/here?search=a', 'page', null, '-', 900],
            'overtaken by a page of the cache' => 4400,
        ], json_decode($this->script(<<<'JS'
            const { installStayInPlace } = await import('./assets/stay_in_place.js');
            const base = 'https://example.test';
            const asked = [];
            const session = { history, navigator: { currentVisit: null }, refresh: (url, options) => asked.push(options.scroll ?? null) };
            let list = [{ dataset: { keptRows: '{"of":"results"}' } }];
            let home = null;
            let notice = null;
            doc.querySelectorAll = () => list;
            doc.querySelector = (selector) => selector === '[data-back-at-top]' ? home : selector === 'main > [data-flash]' ? notice : selector.includes('collection-filter') ? null : { querySelector: () => ({ getBoundingClientRect: () => ({ bottom: 400 }) }) };
            history.location = new URL(base + '/here');
            win.location.href = base + '/here?search=a';
            let pageEnd = Infinity;
            doc.scrollingElement = { set scrollTop(y) { win.scrollY = Math.min(y, pageEnd); } };
            installStayInPlace(session, win);
            let entryOfVisit = null;
            const run = (options, { left = 900, back = 900, end = Infinity, movedTo = left, target = doc.documentElement, overtakenBy = null } = {}) => {
                pageEnd = end;
                win.scrollY = left;
                session.refresh(win.location.href, options);
                const scroll = asked.at(-1);
                const visit = session.navigator.currentVisit = { action: 'replace', refresh: { scroll }, restorationIdentifier: 'new' };
                const headers = {};
                const request = Object.assign(new Event('turbo:before-fetch-request'), { detail: { fetchOptions: { headers } } });
                Object.defineProperty(request, 'target', { value: target });
                doc.dispatchEvent(request);
                const said = () => doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action: session.navigator.currentVisit.action, url: win.location.href } }));
                said();
                if (overtakenBy !== null) {
                    session.navigator.currentVisit = overtakenBy;
                    said();
                }
                win.scrollY = movedTo;
                doc.dispatchEvent(Object.assign(new Event('turbo:before-render'), { detail: { newBody: doc.body } }));
                win.scrollY = back;
                doc.dispatchEvent(new Event('turbo:load'));
                entryOfVisit = visit.restorationIdentifier;
                return [history.location.href.replace(base, ''), history.restorationIdentifier, scroll, decodeURIComponent(headers['X-Kept-Rows'] ?? '-'), win.scrollY];
            };
            const seen = {
                stays: run({ scroll: 'preserve' }),
                'the same entry for what is remembered': entryOfVisit,
                'opened again after it came': run({ scroll: 'preserve' }, { back: 2900 })[4],
                'scrolled on meanwhile': run({ scroll: 'preserve' }, { movedTo: 1500, back: 900 })[4],
                shorter: run({ scroll: 'preserve' }, { left: 9000, back: 4400, end: 4400 })[4],
            };
            home = {};
            seen.home = run({ scroll: 'preserve' })[4];
            home = null;
            notice = {};
            seen['a message to read'] = run({ scroll: 'preserve' })[4];
            notice = null;
            seen['a frame'] = run({ scroll: 'preserve' }, { target: {} })[3];
            seen.plain = run({});
            doc.body = body('links-as-before');
            seen['online event'] = run({ scroll: 'preserve' });
            doc.body = body('');
            seen['overtaken by a page of the cache'] = run({ scroll: 'preserve' }, { left: 9000, back: 4400, overtakenBy: { action: 'restore', refresh: {} } })[4];
            process.stdout.write(JSON.stringify(seen));
            JS), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * In the apps "Show 50 more" drops the kept copy, so Back loads the page there as well: it came with its first 50 rows. They
     * say `turbo:visit` before the request. No press of Back more than before: nothing is added to the history
     */
    public function testTheAppsAskForTheRowsTooAndBackNeedsNoMorePresses(): void
    {
        self::assertMatchesRegularExpression('~^installKeptRows\(Turbo\.session\);$~m', (string) file_get_contents(__DIR__ . '/../assets/app.js'), 'For everybody, not only on the web');

        self::assertSame('[["-","[{\"of\":\"results\"}]","-"],0]', $this->script(<<<'JS'
            const { installKeptRows } = await import('./assets/kept_rows.js');
            const { installStayInPlace } = await import('./assets/stay_in_place.js');
            const kept = new Map();
            let entries = 0;
            const added = () => { entries++; };
            Object.assign(history, { push: added, update: added, location: new URL('https://msp.test/list') });
            Object.assign(win, { addEventListener() {}, history: { pushState: added }, sessionStorage: { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value), removeItem: (key) => kept.delete(key) } });
            win.location = { href: 'https://msp.test/list?sort=newest' };
            const session = { history, navigator: { currentVisit: null }, refresh() {} };
            installKeptRows(session, win);
            installStayInPlace(session, win);
            const show = (rows) => { doc.querySelectorAll = () => rows === null ? [] : [{ dataset: { keptRows: rows } }]; };
            const visit = (action, entry) => {
                history.restorationIdentifier = entry;
                session.navigator.currentVisit = { action, restorationIdentifier: entry };
                doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action } }));
                const headers = {};
                const request = Object.assign(new Event('turbo:before-fetch-request'), { detail: { fetchOptions: { headers } } });
                Object.defineProperty(request, 'target', { value: doc.documentElement });
                doc.dispatchEvent(request);
                show(null);
                doc.dispatchEvent(new Event('turbo:load'));
                return decodeURIComponent(headers['X-Kept-Rows'] ?? '-');
            };
            show(null);
            visit('advance', 'list');
            show('{"of":"results"}');
            const asked = [visit('advance', 'other'), visit('restore', 'list'), visit('restore', 'other')];
            session.refresh('https://msp.test/list?sort=newest', { scroll: 'preserve' });
            process.stdout.write(JSON.stringify([asked, entries]));
            JS));
    }

    /**
     * kept_for_back.js: what a script had opened (the events page's year of past events) belongs to the history entry - the
     * same page visited anew starts as it always does
     */
    public function testWhatAScriptOpenedIsKeptForTheEntry(): void
    {
        self::assertSame('[null,null,{"year":2025,"all":true},null,1,null]', $this->script(<<<'JS'
            const { registerHooks } = await import('node:module');
            registerHooks({ resolve: (name, context, next) => name === '@hotwired/turbo' ? { url: 'data:text/javascript,export const session = globalThis.turboSession;', format: 'module', shortCircuit: true } : next(name, context) });
            const kept = new Map();
            Object.assign(globalThis, { window: win, turboSession: { restorationIdentifier: 'a' } });
            Object.defineProperty(globalThis, 'sessionStorage', { configurable: true, value: { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value) } });
            const { keepForBack, keptForBack } = await import('./assets/kept_for_back.js');
            const seen = [keptForBack('year')];
            keepForBack('year', { year: 2025, all: true });
            turboSession.restorationIdentifier = 'b';
            seen.push(keptForBack('year'));
            turboSession.restorationIdentifier = 'a';
            seen.push(keptForBack('year'), keptForBack('other'), kept.size);
            Object.defineProperty(globalThis, 'sessionStorage', { get() { throw new Error('blocked'); } });
            keepForBack('year', 1);
            seen.push(keptForBack('year'));
            process.stdout.write(JSON.stringify(seen));
            JS));
    }

    private function script(string $script): string
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--input-type=module', '-e', self::SETUP . $script], __DIR__ . '/..');

        return $process->mustRun()->getOutput();
    }
}
