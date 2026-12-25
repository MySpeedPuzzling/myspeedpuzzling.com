<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Sandbox\SandboxMode;
use SpeedPuzzling\Web\Twig\BackInPlaceTwigExtension;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Back and Forward belong to Turbo, on the web too: the page is fetched fresh and shown where it was scrolled. From
 * February to December 2026 app.js answered each with a full page load - every Back started at the top of the page.
 */
final class BackOnTheWebTest extends TestCase
{
    private const string SETUP = <<<'JS'
        import { backReturnsToPlace, installBackOnTheWeb } from './assets/back_in_place.js';
        const doc = Object.assign(new EventTarget(), { querySelector: () => null, documentElement: { style: {}, hasAttribute: (name) => on && name === 'data-back-in-place' } });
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

    /**
     * The switch (docs/features/feature_flags.md "Back on the web"): on everywhere but on production, and never in the apps
     */
    #[DataProvider('provideSwitch')]
    public function testTheSwitchIsOffOnlyOnProduction(bool $sandbox, string $environment, bool $on): void
    {
        self::assertSame($on, new BackInPlaceTwigExtension(new SandboxMode($sandbox), $environment)->backInPlace());
    }

    /**
     * @return iterable<string, array{bool, string, bool}>
     */
    public static function provideSwitch(): iterable
    {
        yield 'production' => [false, 'prod', false];
        yield 'the sandbox, the same image' => [true, 'prod', true];
        yield 'dev' => [false, 'dev', true];
        yield 'tests' => [false, 'test', true];
    }

    /**
     * Off: Back is a full page load as it was, a link is left alone, Turbo's history is not touched. On: Turbo's own visit
     */
    public function testWithoutTheSwitchBackLoadsThePageInFull(): void
    {
        $script = <<<'JS'
            const seen = [];
            for (const action of ['advance', 'restore']) {
                const visit = Object.assign(new Event('turbo:visit', { cancelable: true }), { detail: { action, url: '/there' } });
                doc.dispatchEvent(visit);
                seen.push(`${action}:${visit.defaultPrevented}:${win.location.href}`);
            }
            history.stop();
            history.start();
            seen.push(history.restorationIdentifier, backReturnsToPlace(win));
            process.stdout.write(seen.join(' '));
            JS;

        self::assertSame('advance:false:/here restore:true:/there new false', $this->script($script, on: false));
        self::assertSame('advance:false:/here restore:false:/here page true', $this->script($script));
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
            doc.querySelector = () => ({ querySelector: () => ({ getBoundingClientRect: () => ({ bottom: 100 }) }) });
            history.data = { scrollPosition: { x: 0, y: 9000 } };
            win.scrollY = 4400;
            doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action: 'restore' } }));
            doc.dispatchEvent(new Event('turbo:load'));
            seen.push(win.scrollY);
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
     * kept_for_back.js: what a script had opened (the events page's year of past events) belongs to the history entry - the
     * same page visited anew starts as it always does
     */
    public function testWhatAScriptOpenedIsKeptForTheEntry(): void
    {
        $script = <<<'JS'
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
            JS;

        self::assertSame('[null,null,{"year":2025,"all":true},null,1,null]', $this->script($script));
        self::assertSame('[null,null,null,null,0,null]', $this->script($script, on: false));
    }

    private function script(string $script, bool $on = true): string
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--input-type=module', '-e', sprintf('const on = %s;', $on ? 'true' : 'false') . self::SETUP . $script], __DIR__ . '/..');

        return $process->mustRun()->getOutput();
    }
}
