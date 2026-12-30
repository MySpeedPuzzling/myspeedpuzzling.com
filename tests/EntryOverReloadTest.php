<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A reload in a browser finds what the lists remember for this entry of the history (assets/entry_over_reload.js): after
 * "Show all" the list came back with 50 rows and the browser stopped at the footer.
 */
final class EntryOverReloadTest extends TestCase
{
    #[TestWith(['reload', '/list?q=a', true])]
    #[TestWith(['reload', '/another', false])]
    #[TestWith(['navigate', '/list?q=a', false])]
    #[TestWith(['back_forward', '/list?q=a', false])]
    public function testOnlyAReloadOfTheSameAddressIsTheSameEntry(string $kind, string $address, bool $isSame): void
    {
        self::assertSame($isSame ? 'all' : '50', $this->script(sprintf(<<<'JS'
            // Somebody taps "Show all" and leaves the page by a reload
            const first = page('navigate', '/list?q=a', 'first');
            storage.setItem(rowsOf(first), 'all');
            first.win.dispatchEvent(new Event('pagehide'));

            const second = page(%s, %s, 'second');
            process.stdout.write(storage.getItem(rowsOf(second)) ?? '50');
            JS, json_encode($kind), json_encode($address))));
    }

    public function testAReloadAfterAReload(): void
    {
        self::assertSame('first first', $this->script(<<<'JS'
            page('navigate', '/list', 'first').win.dispatchEvent(new Event('pagehide'));
            const second = page('reload', '/list', 'second');
            second.win.dispatchEvent(new Event('pagehide'));
            process.stdout.write(`${second.history.restorationIdentifier} ${page('reload', '/list', 'third').history.restorationIdentifier}`);
            JS));
    }

    public function testBlockedStorageHurtsNobody(): void
    {
        self::assertSame('second', $this->script(<<<'JS'
            const { win, history } = page('reload', '/list', 'second', { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); } });
            win.dispatchEvent(new Event('pagehide'));
            process.stdout.write(history.restorationIdentifier);
            JS));
    }

    /**
     * In the apps a page loaded again starts at its top (native_scroll_restoration.js)
     */
    public function testItIsForBrowsersOnly(): void
    {
        self::assertMatchesRegularExpression('~if \(!window\.isNativeApp\) \{[^}]*keepEntryOverReload\(Turbo\.session\.history\);[^}]*\}~', (string) file_get_contents(__DIR__ . '/../assets/app.js'));
    }

    private function script(string $script): string
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $setup = <<<'JS'
            import { keepEntryOverReload } from './assets/entry_over_reload.js';
            const kept = new Map();
            const storage = { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value) };
            // Turbo's History has given the entry a new identifier by the time app.js runs
            const page = (type, address, identifier, sessionStorage = storage) => {
                const win = Object.assign(new EventTarget(), { sessionStorage, location: { href: `https://example.com${address}` }, performance: { getEntriesByType: () => [{ type }] } });
                const history = { restorationIdentifier: identifier, replace(location, entry) { this.restorationIdentifier = entry; } };
                keepEntryOverReload(history, win);
                return { win, history };
            };
            const rowsOf = ({ win, history }) => `rows:${history.restorationIdentifier}:${win.location.href}`;

            JS;
        $process = new Process([$node, '--input-type=module', '-e', $setup . $script], __DIR__ . '/..');

        return $process->mustRun()->getOutput();
    }
}
