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
        const doc = Object.assign(new EventTarget(), { documentElement: { style: {}, hasAttribute: (name) => on && name === 'data-back-in-place' } });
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
        self::assertSame('0 4400 4400', $this->script(<<<'JS'
            const seen = [];
            for (const [action, y] of [['restore', 9000], ['restore', 5200], ['advance', 9000]]) {
                doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action } }));
                history.data = { scrollPosition: { x: 0, y } };
                win.scrollY = 4400;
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

    private function script(string $script, bool $on = true): string
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--input-type=module', '-e', sprintf('const on = %s;', $on ? 'true' : 'false') . self::SETUP . $script], __DIR__ . '/..');

        return $process->mustRun()->getOutput();
    }
}
