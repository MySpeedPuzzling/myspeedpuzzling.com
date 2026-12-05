<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Stage B of the apps' page cache (assets/native_page_refresh.js, docs/features/mobile-apps/native-chrome.md "Page cache,
 * stage B") on the real Turbo of node_modules in jsdom, driven like both Hotwire Native adapters drive a visit
 * (tests/native-page-refresh-harness.mjs): Back shows the copy of a class B page at once, then one GET of the same URL is
 * morphed into its <main> without a visit - what the player opened stays open, Live Components re-render themselves,
 * typed text is kept - and anything unexpected falls back to Turbo's own same-URL replace visit.
 * NativePageCacheScriptTest pins the Turbo version the module was written for.
 */
final class NativePageRefreshScriptTest extends TestCase
{
    public function testBackShowsTheCopyThenMorphsTheFreshPageIn(): void
    {
        $result = $this->harness(['scenario' => 'back']);

        self::assertTrue($result['installed']);

        // One visit only - the restore; the refresh is no visit (no new screen, no loading state, no timing sample)
        self::assertSame([['started', 'restore'], ['rendered', null], ['completed', null]], array_map(
            static fn (array $entry): array => [$entry['event'], $entry['action'] ?? null],
            $this->list($result, 'log'),
        ));
        self::assertTrue($this->list($result, 'log')[0]['hasCachedSnapshot']);

        /** @var array<string, mixed> $atRender */
        $atRender = $result['atRender'];
        self::assertSame('puzzle v1', $atRender['text'], 'the copy at once');
        self::assertTrue($atRender['restored']);

        // One GET of the page itself, for HTML
        self::assertSame([['path' => '/en/puzzle/1', 'accept' => 'text/html, application/xhtml+xml']], $result['requests']);

        /** @var array<string, mixed> $after */
        $after = $result['after'];
        self::assertSame('puzzle v2', $after['text'], 'the fresh content');
        self::assertSame(2, $after['rows'], 'a new row came');
        self::assertSame('Moremore v2', $after['more']);
        self::assertSame('outside v1', $after['outside'], 'only <main> is morphed');
        self::assertSame('v2', $after['renderedAt'], 'the head metas follow the fresh page');

        // What the player opened stays as they left it
        self::assertTrue($after['detailsOpen']);
        self::assertTrue($after['answerShown']);
        self::assertTrue($after['barVisible'], 'a controller\'s own class');
        self::assertFalse($after['barInert'], 'a controller\'s own attribute');

        // Live Components: never morphed from outside; a loaded one re-renders itself (at once, beside the GET), a lazy
        // placeholder and the search do not
        self::assertSame('times v1', $after['times']);
        self::assertSame(['PuzzleTimes'], $result['rendered']);
        // Asked without the page's URL: a late answer can never put that URL over the next page's (iOS has no Navigation API)
        self::assertSame([['path' => '/en/_components/PuzzleTimes', 'liveUrl' => null]], $result['componentRequests']);

        // A fresh page now: no longer a copy, stamped again (a later copy starts its 10 minutes from now)
        self::assertFalse($after['restored']);
        self::assertIsString($after['fetchedAt']);
        self::assertIsString($result['fetchedBefore']);
        self::assertGreaterThanOrEqual((int) $result['fetchedBefore'], (int) $after['fetchedAt']);
    }

    public function testAClassAPageIsNotRefreshed(): void
    {
        $result = $this->harness(['scenario' => 'class-a', 'start' => 'a']);

        self::assertSame([], $result['requests']);
        self::assertSame('faq v1', $this->after($result)['text']);
    }

    public function testAnAnswerThatCannotBeMorphedFallsBackToTurbosOwnRefresh(): void
    {
        foreach (['status', 'redirect', 'viewer', 'not-b'] as $kind) {
            $result = $this->harness(['scenario' => 'fallback', 'kind' => $kind]);
            $proposals = array_values(array_filter($this->list($result, 'log'), static fn (array $entry): bool => $entry['event'] === 'proposed'));

            self::assertNotSame([], $proposals, $kind);
            // The same URL as a replace visit: the shells treat it as a refresh of the page, never a new screen
            self::assertSame(['/en/puzzle/1', 'replace'], [$proposals[0]['path'], $proposals[0]['action']], $kind);
        }
    }

    public function testOfflineKeepsTheCopy(): void
    {
        $result = $this->harness(['scenario' => 'offline']);

        self::assertSame('puzzle v1', $this->after($result)['text']);
        self::assertSame(['started', 'rendered', 'completed'], array_column($this->list($result, 'log'), 'event'));
    }

    public function testWhatThePlayerTypesIsKept(): void
    {
        $result = $this->harness(['scenario' => 'typing']);

        self::assertSame('typed', $this->after($result)['note']);
        self::assertSame('puzzle v2', $this->after($result)['text'], 'the rest is refreshed');
    }

    public function testAnAnswerAfterThePlayerWentOnIsDropped(): void
    {
        $result = $this->harness(['scenario' => 'left-before-answer']);

        self::assertSame('guides', $this->after($result)['text']);
        self::assertNull($this->after($result)['times'], 'nothing of the page left is morphed into the next one');
    }

    public function testATomSelectPickerIsTakenBackInTheCopyNotOnTheLivePage(): void
    {
        $result = $this->harness([
            'scenario' => 'tomselect-copy',
            'extraMain' => '<select id="ts" class="form-select tomselected ts-hidden-accessible" tabindex="-1"><option value="" selected>Any</option></select>'
                . '<div class="ts-wrapper single"><div class="ts-control"><input id="ts-ts-control" value=""></div></div><div class="flatpickr-calendar"></div>',
        ]);

        self::assertSame([1, 1], [$result['livePageWrappers'], $result['livePageTomselected']], 'the live page keeps its picker');
        self::assertTrue($result['cached'], 'a page with a picker is kept');
        self::assertSame([0, 0, null, 0], [$result['wrappers'], $result['tomselected'], $result['selectTabindex'], $result['calendars']]);
    }

    public function testAFieldALiveComponentChangedDoesNotKeepTheCopyAway(): void
    {
        self::assertTrue($this->harness(['scenario' => 'changed-field', 'where' => 'live'])['cached']);
        self::assertFalse($this->harness(['scenario' => 'changed-field', 'where' => 'form'])['cached'], 'typed by the player: not kept');
    }

    /**
     * @param array<string, mixed> $result
     * @return list<array<string, mixed>>
     */
    private function list(array $result, string $field): array
    {
        /** @var list<array<string, mixed>> $entries */
        $entries = $result[$field];

        return $entries;
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function after(array $result): array
    {
        /** @var array<string, mixed> $after */
        $after = $result['after'];

        return $after;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function harness(array $input): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/../../native-page-refresh-harness.mjs']);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, mixed> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result;
    }
}
