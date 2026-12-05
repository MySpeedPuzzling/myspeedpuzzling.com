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

        // Live Components: never morphed from outside; a loaded one re-renders itself - here from its own markup in the
        // fresh page (same props: no second request); a lazy placeholder and the search do not
        self::assertSame('times v1', $after['times'], 'the stub component renders nothing');
        self::assertSame(['PuzzleTimes'], $result['rendered']);
        self::assertSame([], $result['componentRequests']);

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

    public function testATooManyRequestsOrAServerErrorKeepsTheCopy(): void
    {
        foreach ([429, 500, 503] as $status) {
            $result = $this->harness(['scenario' => 'keep-copy', 'status' => $status]);

            self::assertSame(['started', 'rendered', 'completed'], array_column($this->list($result, 'log'), 'event'), "{$status}: no visit, no error screen");
            self::assertSame('puzzle v1', $this->after($result)['text'], (string) $status);
        }
    }

    public function testTabsAControllerSwitchedStaySwitched(): void
    {
        $tabs = '<section data-controller="players-tabs">'
            . '<button id="t1" role="tab" aria-selected="true" tabindex="0" data-players-tabs-target="tab">A</button>'
            . '<button id="t2" role="tab" aria-selected="false" tabindex="-1" data-players-tabs-target="tab">B</button>'
            . '<div id="p1" role="tabpanel" data-players-tabs-target="panel">pa</div>'
            . '<div id="p2" role="tabpanel" data-players-tabs-target="panel" hidden>pb</div></section>';
        $result = $this->harness(['scenario' => 'tabs', 'extraMain' => $tabs]);

        self::assertSame(['t2Selected' => 'true', 't2Tabindex' => '0', 'p1Hidden' => true, 'p2Hidden' => false, 'panelText' => 'pb'], $result['tabs']);
        self::assertSame('puzzle v2', $this->after($result)['text'], 'the rest is refreshed');
    }

    public function testALoadedFrameStaysUnlessTheFreshPageDroppedIt(): void
    {
        $parts = '<turbo-frame id="rating" src="/en/rating" loading="lazy" complete>rating</turbo-frame><div id="ignored" data-live-ignore>x</div>';

        $kept = $this->harness(['scenario' => 'gone-parts', 'extraMain' => $parts, 'freshExtraMain' => '<turbo-frame id="rating" src="/en/rating" loading="lazy"></turbo-frame><div id="ignored" data-live-ignore>y</div>']);
        self::assertSame(['rating', 'x'], [$kept['frame'], $kept['ignored']], 'the loaded content stays');

        // A profile turned private: the fresh page has no rating card any more
        $gone = $this->harness(['scenario' => 'gone-parts', 'extraMain' => $parts]);
        self::assertSame([null, null], [$gone['frame'], $gone['ignored']]);
    }

    /**
     * The real Live Component library (vendor/symfony/ux-live-component) run by Stimulus: it keeps only the client changes
     * it saw after its own connect, so on a restored copy a re-render would close what the player opened. The module lays
     * those states back after every re-render that changes no prop.
     */
    public function testWhatThePlayerOpenedInsideALiveComponentStaysOpen(): void
    {
        $opened = ['colShown' => true, 'togCollapsed' => false, 'togExpanded' => 'true', 'listExpanded' => true, 'detailsOpen' => true, 'showMoreExpanded' => true, 'spinnerHidden' => true, 'busy' => false];

        // Same props as the fresh page's markup: rendered from that markup, no request of its own
        $same = $this->harness(['scenario' => 'live-states', 'start' => 'live', 'real' => true]);
        self::assertSame(['times' => 'times v2', ...$opened], $same['live']);
        self::assertSame(['started', 'rendered', 'completed'], array_column($this->list($same, 'log'), 'event'));
        // The only request is the later 60 s-like refresh (the library's own, with its URL)
        self::assertCount(1, $this->list($same, 'componentRequests'));
        self::assertSame(['times' => 'times v4', ...$opened], $same['later'], 'a later re-render keeps them too');

        // Props the player changed (a filter): asked from the server, without `X-Live-Url`
        $differ = $this->harness(['scenario' => 'live-states', 'start' => 'live', 'real' => true, 'propsDiffer' => true]);
        self::assertSame(['times' => 'times v3', ...$opened], $differ['live']);
        self::assertNull($this->list($differ, 'componentRequests')[0]['liveUrl']);
        self::assertSame(['times' => 'times v4', ...$opened], $differ['later']);
    }

    /**
     * Back lands where the player left (F16): a picker the library puts back as the server's plain field is rebuilt by
     * its controller a microtask later - for that moment the page above is 32 px taller. Measured at once, the scroll
     * followed that moment and stayed 32 px off; measured at the next frame it moves only for what really came above.
     * Whatever scrolled the page meanwhile (the player's fling) wins. The pictures shown before the re-render stay
     * shown (the library takes their `loaded` away; `onload` never fires again for a picture already loaded).
     */
    public function testBackLandsWhereThePlayerLeft(): void
    {
        $settled = $this->anchor(['scenario' => 'anchor', 'start' => 'live', 'real' => true, 'picker' => true]);
        self::assertSame(32, $settled['transientSeen'], 'the picker is the plain field when the re-render is done');
        self::assertSame(1, $settled['built'], 'and built again after it');
        self::assertSame([400, 400, 0], [$settled['topBefore'], $settled['topAfter'], $settled['scrolled']], 'no scroll for a moment that passed');
        self::assertSame('times v2', $settled['times']);
        self::assertTrue($settled['pictureShown']);

        $grown = $this->anchor(['scenario' => 'anchor', 'start' => 'live', 'real' => true, 'picker' => true, 'grown' => true]);
        self::assertSame([400, 400, 40], [$grown['topBefore'], $grown['topAfter'], $grown['scrolled']], 'a row that came above: the page follows it');

        // Two components re-rendered side by side (the profile has four): the change laid back first already moved the page
        // for everything above - the second one does not move it back
        $two = $this->anchor(['scenario' => 'anchor', 'start' => 'live', 'real' => true, 'picker' => true, 'grown' => true, 'second' => true]);
        self::assertSame([400, 40, 'second v2'], [$two['topAfter'], $two['scrolled'], $two['second']]);

        // A finger on the page while the refresh runs: from then on the scroll is the player's
        $touched = $this->anchor(['scenario' => 'anchor', 'start' => 'live', 'real' => true, 'picker' => true, 'grown' => true, 'touch' => true]);
        self::assertSame(0, $touched['scrolled'], 'nothing laid back after a touch');

        // The player flings the page while the refresh runs (no touch event comes with the fling): their scroll wins
        $flung = $this->anchor(['scenario' => 'anchor', 'start' => 'live', 'real' => true, 'picker' => true, 'grown' => true, 'fling' => true]);
        self::assertSame([0, 800], [$flung['scrolled'], $flung['y']], 'never pulled back to where the refresh started');
    }

    public function testAModelChangedDuringTheRefreshIsSentToTheServer(): void
    {
        $result = $this->harness(['scenario' => 'unsent-model', 'start' => 'live', 'real' => true]);

        /** @var array<string, mixed> $unsent */
        $unsent = $result['unsent'];
        self::assertSame(['{"category":"pair"}'], $unsent['sentToServer'], 'not answered from the fresh page: the change goes to the server');
        self::assertSame(0, $unsent['dirty'], 'nothing left unsent');
        self::assertSame('times v3', $unsent['times'], 'the server\'s answer');
    }

    public function testAComponentWhoseRequestFailsIsNotLeftBusy(): void
    {
        $result = $this->harness(['scenario' => 'live-states', 'start' => 'live', 'real' => true, 'propsDiffer' => true, 'componentsOffline' => true]);

        /** @var array<string, mixed> $live */
        $live = $result['live'];
        self::assertSame(['times v1', false], [$live['times'], $live['busy']], 'the copy stays, the component free');

        /** @var array<string, mixed> $later */
        $later = $result['later'];
        self::assertSame('times v4', $later['times'], 'a later render goes through');
    }

    public function testAStaleChecksumReloadsThePage(): void
    {
        $result = $this->harness(['scenario' => 'live-states', 'start' => 'live', 'real' => true, 'propsDiffer' => true, 'staleChecksum' => true]);
        $proposals = array_values(array_filter($this->list($result, 'log'), static fn (array $entry): bool => $entry['event'] === 'proposed'));

        self::assertSame(['/en/puzzle/1', 'replace'], [$proposals[0]['path'] ?? null, $proposals[0]['action'] ?? null]);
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
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function anchor(array $input): array
    {
        /** @var array<string, mixed> $anchor */
        $anchor = $this->harness($input)['anchor'];

        return $anchor;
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
