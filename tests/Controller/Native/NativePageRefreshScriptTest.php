<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Tests\ScriptHarnessProcess;

/**
 * Stage B of the apps' page cache (assets/native_page_refresh.js, docs/features/mobile-apps/native-chrome.md "Page cache,
 * stage B") on the real Turbo of node_modules in jsdom, driven like both Hotwire Native adapters drive a visit
 * (tests/native-page-refresh-harness.mjs): Back shows the copy of a class B page at once, then one GET of the same URL is
 * morphed into its <main> without a visit - what the player opened stays open, Live Components re-render themselves,
 * typed text is kept - and anything unexpected falls back to Turbo's own same-URL replace visit.
 * NativePageCacheScriptTest pins the Turbo version the module was written for. One node process for the class, each
 * scenario in a fresh window with fresh modules on a virtual clock (ScriptHarnessProcess).
 */
final class NativePageRefreshScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/../../native-page-refresh-harness.mjs';
    private const string BANNER = '<div class="container mt-3"><div class="alert alert-warning" role="status" data-email-unverified>Please confirm your e-mail address</div></div>';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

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
        // No loading state of its own for a background re-render: the component (never the whole page) is marked quiet
        // only while it runs
        self::assertSame([false, [true], false], [$result['quietBefore'], $result['quietDuringRender'], $result['quietAfter']]);
        self::assertSame([false], $result['quietPageWide']);

        // A fresh page now: no longer a copy, stamped again (a later copy starts its 10 minutes from now)
        self::assertFalse($after['restored']);
        self::assertIsString($after['fetchedAt']);
        self::assertIsString($result['fetchedBefore']);
        self::assertGreaterThanOrEqual((int) $result['fetchedBefore'], (int) $after['fetchedAt']);
    }

    /**
     * One puzzle's times in steps (times_board_controller.js, PuzzleTimesRowsController) on the web and in the apps: rows from both
     * ends, and none of them between the rows of a list that is drawn anew. The same scenarios in a real browser:
     * tests/puzzle-times-browser.mjs
     */
    public function testOnePuzzlesTimesOpenInStepsAndStartAnewWithTheirList(): void
    {
        $scenarios = ['itOpensFromBothEnds', 'anotherListStartsFromItsTop', 'theSameListDrawnAgainKeepsItsRows', 'anAnswerThatComesTooLateHasNoPlace', 'withoutAnAnswerTheButtonWorksAgain', 'twoTapsAtOnceAreOne'];

        foreach ($scenarios as $name) {
            foreach ([false, true] as $app) {
                $result = $this->harness(['scenario' => 'times', 'start' => 'times', 'real' => true, 'name' => $name, 'app' => $app]);
                self::assertTrue($result['done'], $name);
                self::assertSame($app, $result['held'], "{$name}: the apps' background refresh leaves the opened rows alone, the web has none");
            }
        }
    }

    /**
     * A full Times board (class B since 2026-12-07, native-chrome.md "Times boards as B"): the gap row's reveal by a real
     * Turbo Stream answer (LadderRowsController) with the real times_board_controller.js. The rows it brings are the
     * script's, not the board's Live render: from the tap on, the board holds a `data-msp-refresh-hold` mark, so the
     * refresh never re-renders it - on Back the copy keeps rows 3-8, the gap row stays gone and "Show more" keeps the new
     * window; when shown again the same. The rest of the page is refreshed. The reveal's GET form drops no copy (else the
     * board's own copy would not be kept), and the copy carries no announcer (it would focus row 3 again - a jump)
     */
    public function testAFullBoardHoldsItsRevealedRowsOverTheRefresh(): void
    {
        $revealed = ['row-0', 'row-1', 'row-2', 'row-3', 'row-4', 'row-5', 'row-6', 'row-7', 'row-8'];

        foreach (['back', 'shown'] as $via) {
            $result = $this->harness(['scenario' => 'board', 'start' => 'board', 'real' => true, 'reveal' => true, 'via' => $via]);

            self::assertSame($revealed, $result['revealed'], "{$via}: the stream put rows 3-8 in the gap row's place");
            self::assertSame(['text/vnd.turbo-stream.html, text/html, application/xhtml+xml'], $result['rowRequests']);
            self::assertTrue($result['heldAfterReveal']);
            self::assertTrue($result['generationKept'], "{$via}: a GET answered with a Turbo Stream drops no copy");
            self::assertSame(['rows' => $revealed, 'limit' => '8', 'text' => 'board v1', 'held' => true], $result['board'], "{$via}: the board as the player left it, not re-rendered");
            self::assertSame('puzzle v2', $result['page'], "{$via}: the page around it is refreshed");
            self::assertSame([], $result['focusedAfter'], "{$via}: nothing focused again - the page stays where it was");
            if ($via === 'back') {
                self::assertSame([true], $result['backFromCopy'], 'Back shows the copy kept with the revealed rows');
            }
        }

        // Tapped while the refresh's GET runs: the mark is there before the board's re-render - it is not re-rendered
        $duringGet = $this->harness(['scenario' => 'board', 'start' => 'board', 'real' => true, 'tapDuringGet' => true, 'via' => 'back']);
        self::assertSame(['rows' => $revealed, 'limit' => '8', 'text' => 'board v1', 'held' => true], $duringGet['board']);
        self::assertSame('puzzle v2', $duringGet['page']);
    }

    /**
     * A full board with nothing revealed is re-rendered like the overview's boards (from the fresh page's markup); a first
     * reveal that brought nothing (204) leaves it so
     */
    public function testAFullBoardWithNothingRevealedIsRefreshed(): void
    {
        $fresh = ['rows' => ['row-0', 'row-1', 'gap', 'row-8'], 'limit' => '2', 'text' => 'board v2', 'held' => false];

        foreach (['back', 'shown'] as $via) {
            $result = $this->harness(['scenario' => 'board', 'start' => 'board', 'real' => true, 'via' => $via]);
            self::assertSame($fresh, $result['board'], $via);
            self::assertSame('puzzle v2', $result['page'], $via);
        }

        $nothing = $this->harness(['scenario' => 'board', 'start' => 'board', 'real' => true, 'reveal' => true, 'rowsStatus' => 204, 'via' => 'back']);
        self::assertCount(1, $this->list($nothing, 'rowRequests'));
        self::assertFalse($nothing['heldAfterReveal'], 'nothing came: the mark is taken away again');
        self::assertTrue($nothing['buttonsReady']);
        self::assertSame($fresh, $nothing['board']);

        // No connection: the request fails (`success: false`) - no rows, no mark
        $offline = $this->harness(['scenario' => 'board', 'start' => 'board', 'real' => true, 'reveal' => true, 'rowsOffline' => true, 'via' => 'back']);
        self::assertCount(1, $this->list($offline, 'rowRequests'));
        self::assertFalse($offline['heldAfterReveal'], 'a failed request: the mark is taken away again');
        self::assertTrue($offline['buttonsReady']);
        self::assertSame($fresh, $offline['board']);
    }

    /**
     * "Show more" tapped, then a link before the answer: Turbo cancels the reveal (its end carries neither `success` nor
     * an answer). No row came, so the mark goes with it - the copy kept for Back holds the first window and is refreshed,
     * never held stale under a fresh page
     */
    public function testARevealCutOffByLeavingThePageLeavesNoHold(): void
    {
        $cutOff = $this->harness(['scenario' => 'board', 'start' => 'board', 'real' => true, 'reveal' => true, 'rowsDelayMs' => 3000, 'via' => 'back']);

        self::assertTrue($cutOff['heldAfterReveal'], 'held while its answer is on the way');
        self::assertSame([true], $cutOff['backFromCopy']);
        self::assertSame(['rows' => ['row-0', 'row-1', 'gap', 'row-8'], 'limit' => '2', 'text' => 'board v2', 'held' => false], $cutOff['board'], 'the board refreshed with the page');
        self::assertSame('puzzle v2', $cutOff['page']);
    }

    /**
     * A tap while the refresh re-renders the board (`data-msp-quiet-render` on its root) waits for that render - the
     * render would put the gap row back over the rows it brings - and is then sent; the web never holds (no page cache)
     */
    public function testATapDuringTheBoardsReRenderWaitsForIt(): void
    {
        $quiet = $this->harness(['scenario' => 'board', 'start' => 'board', 'real' => true, 'reveal' => true, 'quiet' => true]);
        self::assertSame(['requests' => 0, 'rows' => ['row-0', 'row-1', 'gap', 'row-8'], 'held' => false, 'disabled' => true], $quiet['atTap'], 'nothing sent while it renders; the other button waits');
        self::assertSame(['row-0', 'row-1', 'row-2', 'row-3', 'row-4', 'row-5', 'row-6', 'row-7', 'row-8'], $quiet['revealed'], 'sent once the render is done');
        self::assertCount(1, $this->list($quiet, 'rowRequests'));
        self::assertTrue($quiet['heldAfterReveal']);
        self::assertTrue($quiet['buttonsReady']);

        // The library's own re-render from the server (`aria-busy` on the root, a real morph): the tap waits, then is sent
        // from the form the morph kept - the rows land after the render, held
        $live = $this->harness(['scenario' => 'board', 'start' => 'board', 'real' => true, 'liveRender' => true, 'componentDelayMs' => 400]);
        self::assertSame('true', $live['busyAtTap']);
        self::assertSame(['requests' => 0, 'rows' => ['row-0', 'row-1', 'gap', 'row-8'], 'held' => false, 'disabled' => true], $live['atTap']);
        self::assertSame(['1 v3', '2 v3', '3 v1', '4 v1', '5 v1', '6 v1', '7 v1', '8 v1', '9 v3'], $live['rowTexts'], 'the morph first, then the revealed rows');
        self::assertSame('board v3', $live['boardTextAfterRender']);
        self::assertCount(1, $this->list($live, 'rowRequests'));
        self::assertTrue($live['heldAfterReveal']);
        self::assertTrue($live['buttonsReady']);
        /** @var array{limit: null|string} $board */
        $board = $live['board'];
        self::assertSame('8', $board['limit']);

        $web = $this->harness(['scenario' => 'board', 'start' => 'board', 'real' => true, 'reveal' => true, 'app' => false]);
        self::assertSame(['row-0', 'row-1', 'row-2', 'row-3', 'row-4', 'row-5', 'row-6', 'row-7', 'row-8'], $web['revealed']);
        self::assertFalse($web['heldAfterReveal'], 'the web: no mark');
        self::assertSame(['gap-down', 'row-2'], $web['focusedAtReveal'], 'the tapped button, then the first new row (as before)');
    }

    /**
     * The puzzle list (class B): while "Show more" appended pages, its grid carries `data-msp-refresh-hold` - PuzzleSearch
     * is not re-rendered (that would drop the pages, a jump) on Back nor when shown again; the rest of the page is
     */
    public function testAComponentHoldingAppendedPagesIsNotReRendered(): void
    {
        $back = $this->harness(['scenario' => 'back', 'hold' => true]);
        self::assertSame([], $back['rendered'], 'Back: the copy keeps the appended pages');
        self::assertSame('puzzle v2', $this->after($back)['text'], 'the page around it is refreshed');
        // The held list is as old as before: the page keeps its stamp, so the copies' 10-minute cap counts from its fetch
        self::assertSame($back['fetchedBefore'], $this->after($back)['fetchedAt']);
        self::assertFalse($this->after($back)['restored']);

        // The mark is a child of the grid: a re-render of the component by the library (a filter) takes it away
        $mark = $this->harness(['scenario' => 'grid-mark', 'start' => 'live', 'real' => true, 'grid' => true]);
        self::assertSame(['kept' => false, 'text' => 'completed v3'], $mark['mark']);

        $shown = $this->harness(['scenario' => 'shown-again', 'hold' => true]);
        self::assertSame([], $shown['rendered'], 'shown again: the same');
        self::assertCount(1, $this->list($shown, 'requests'));
    }

    /**
     * The puzzle list's grid is replaced as a whole by the library (`data-skip-morph`): its pictures come as new nodes - the
     * ones that were shown get `loaded` back at once (no fade-in of every picture on each Back)
     */
    public function testPicturesOfAPartReplacedAsAWholeStayShown(): void
    {
        $result = $this->harness(['scenario' => 'grid-pictures', 'start' => 'live', 'real' => true, 'grid' => true]);

        /** @var array<string, mixed> $grid */
        $grid = $result['grid'];
        self::assertSame(['replaced' => true, 'loaded' => true, 'text' => 'completed v2'], $grid);
    }

    public function testAPageLeftDuringABackgroundReRenderIsNotLeftQuiet(): void
    {
        $result = $this->harness(['scenario' => 'quiet-left', 'renderHangs' => true]);

        self::assertSame([true, false], [$result['quietWhileHanging'], $result['quietOnTheNextPage']]);

        // A hung render on a page the player stays on: its loading states come back after the cap
        $capped = $this->harness(['scenario' => 'quiet-cap', 'renderHangs' => true, 'quietCapMs' => 2000]);
        self::assertSame([true, false], [$capped['quietWhileHanging'], $capped['quietAfterCap']]);
    }

    /**
     * A re-render that carries the player's own change (a search typed while the GET ran, waiting for its debounce): it
     * asks the server with the page's URL (the search's URL is theirs) and shows its loading state - they asked for it
     */
    public function testARenderCarryingThePlayersChangeIsNotQuietAndKeepsItsUrl(): void
    {
        $result = $this->harness(['scenario' => 'back', 'dirty' => ['query' => 'ravens']]);

        self::assertSame(['PuzzleTimes'], $result['rendered']);
        self::assertSame([false], $result['quietDuringRender']);
        $requests = $this->list($result, 'componentRequests');
        self::assertCount(1, $requests);
        /** @var array<string, mixed> $request */
        $request = $requests[0];
        self::assertSame('/en/puzzle/1', $request['liveUrl']);

        // What a restored copy's rebuilt picker leaves (the puzzle list's filters: "" over null) is no change of the
        // player's: the server is asked (the change is unsent), quietly and without the page's URL
        $artefact = $this->harness(['scenario' => 'back', 'dirty' => ['brand' => '']]);
        self::assertSame([true], $artefact['quietDuringRender']);
        $requests = $this->list($artefact, 'componentRequests');
        self::assertCount(1, $requests);
        /** @var array<string, mixed> $request */
        $request = $requests[0];
        self::assertNull($request['liveUrl']);
    }

    /**
     * "Show more" tapped while the refresh's GET runs: the component holds the pages now - asked again right before its
     * re-render, it is not re-rendered, and the page keeps its stamps (the held list is as old as the copy)
     */
    public function testAHoldThatCameDuringTheRequestStopsTheReRender(): void
    {
        $result = $this->harness(['scenario' => 'back', 'holdDuringGet' => true]);

        self::assertSame([], $result['rendered']);
        self::assertSame('puzzle v2', $this->after($result)['text'], 'the page around it is refreshed');
        self::assertSame($result['fetchedBefore'], $this->after($result)['fetchedAt']);
    }

    public function testTheConnectionBackRefreshesACopyShownOffline(): void
    {
        $result = $this->harness(['scenario' => 'back-online']);

        self::assertSame(0, $result['offlineRequests']);
        /** @var array<string, mixed> $offline */
        $offline = $result['offline'];
        self::assertSame('puzzle v1', $offline['text']);
        self::assertSame('puzzle v2', $this->after($result)['text'], 'online again: refreshed');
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

        // The player flings the page while the refresh runs (no touch event comes with the fling): their scroll wins - also
        // net of the fling nothing is laid back: on iOS a scrollBy during momentum stops the fling dead (walked 2026-12-06,
        // native-chrome.md "Rows that arrive above during a fling")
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
     * Shown again (Jan's F17): a tab switched back to, the app back in front. A page with the meta fetched more than
     * SHOWN_AGAIN_AFTER_MS ago is refreshed in place in the background, like a copy after Back - here an e-mail verified
     * meanwhile takes the banner away. The flash still on the live page stays; outside <main> the comparison launcher
     * follows the fresh page, nothing else is touched.
     */
    public function testAPageShownAgainIsRefreshedInPlace(): void
    {
        $result = $this->harness([
            'scenario' => 'shown-again',
            'notices' => self::BANNER,
            'freshNotices' => '',
            'flash' => true,
            'launcher' => 'Compare 1',
            'freshLauncher' => 'Compare 2',
            'freshFloating' => '<div class="floating-message" data-toast-target="message">On your wishlist</div>',
        ]);

        self::assertSame([], $this->list($result, 'log'), 'no visit: no loading state, no new screen');
        self::assertSame([['path' => '/en/puzzle/1', 'accept' => 'text/html, application/xhtml+xml']], $result['requests']);
        self::assertSame([], $result['noticeRequests'], 'the page itself brings its notices');

        $after = $this->after($result);
        self::assertSame('puzzle v2', $after['text']);
        self::assertFalse($after['banner'], 'the e-mail verified meanwhile: the banner is gone');
        self::assertSame('Saved', $after['flash'], 'a flash on the live page stays');
        self::assertSame('On your wishlist', $after['floating'], 'what the sheet over it said is not lost with the fresh copy');
        self::assertSame(['Compare 2', true, 1], [$after['launcher'], $after['launcherClass'], $after['spacers']], 'the launcher follows the fresh page');
        self::assertSame('outside v1', $after['outside'], 'nothing else outside <main> is touched');
        self::assertFalse($after['restored']);

        // The launcher gone from the fresh page (the line-up emptied in another tab): it goes, and the body's class with it
        $gone = $this->after($this->harness(['scenario' => 'shown-again', 'launcher' => 'Compare 1', 'freshLauncher' => null]));
        self::assertSame([null, false, 0], [$gone['launcher'], $gone['launcherClass'], $gone['spacers']]);
    }

    /**
     * The month shared in the editor over Home: the Puzzled card comes in the month card's place. A refresh keeps what a
     * controller set on its element (class, style), so without ids of their own the one became the other in its colours.
     */
    public function testTheMonthCardNeverBecomesThePuzzledCardInItsColours(): void
    {
        $root = static function (string $template): string {
            $source = (string) file_get_contents(__DIR__ . '/../../../templates/' . $template);
            self::assertSame(1, preg_match('/<div (class="(?:month-card|puzzled-entry) mb-3"\s+id="[a-z-]+")/', $source, $found), $template . ': the card has an id');

            return '<div ' . preg_replace('/\s+/', ' ', $found[1]);
        };
        $month = $root('month_recap/_card.html.twig') . ' data-controller="month-card" style="--month-card-ground: pink">December</div>';
        $puzzled = $root('puzzled/_entry_card.html.twig') . ' data-controller="dismiss-hint">Puzzled</div>';
        $slot = static fn(string $card): string => '<div id="card-slot">' . $card . '</div>';

        foreach ([[$month, $puzzled], [$puzzled, $month]] as [$before, $fresh]) {
            $after = $this->after($this->harness(['scenario' => 'shown-again', 'extraMain' => $slot($before), 'freshExtraMain' => $slot($fresh)]));
            self::assertSame($fresh, $after['card']);
        }

        // The same card again keeps the colours its controller gave it: no blink
        $plain = str_replace(' style="--month-card-ground: pink"', '', $month);
        $after = $this->after($this->harness(['scenario' => 'shown-again', 'extraMain' => $slot($month), 'freshExtraMain' => $slot($plain)]));
        self::assertSame($month, $after['card']);
    }

    /**
     * The launcher slipped away while scrolling (`is-away`, comparison_launcher_controller.js) is the same launcher as the
     * fresh page's: kept as it is, still away - no pill popping up under the reader's thumb. A changed one is replaced.
     */
    public function testALauncherThatSlippedAwayIsNotReplacedByTheSameOne(): void
    {
        $same = $this->after($this->harness(['scenario' => 'shown-again', 'launcher' => 'Compare 1', 'freshLauncher' => 'Compare 1', 'launcherAway' => true]));
        self::assertSame('puzzle v2', $same['text']);
        self::assertSame(['Compare 1', true, true, 1], [$same['launcher'], $same['launcherKept'], $same['launcherAway'], $same['spacers']]);

        $changed = $this->after($this->harness(['scenario' => 'shown-again', 'launcher' => 'Compare 1', 'freshLauncher' => 'Compare 2', 'launcherAway' => true]));
        self::assertSame(['Compare 2', false, false, 1], [$changed['launcher'], $changed['launcherKept'], $changed['launcherAway'], $changed['spacers']]);
    }

    /**
     * The live event pill's words follow the clock ("in 1 min" → "Live", live_event_pill_controller.js), so its HTML
     * never matches a fresh render: the refresh compares its `data-refresh-key` (what it links to and its windows). The
     * same event keeps the very pill (an open list stays open), another one replaces it.
     */
    public function testTheLiveEventPillIsComparedByWhatItIsNotByItsWords(): void
    {
        $same = $this->after($this->harness(['scenario' => 'shown-again', 'pill' => ['k1', 'in 1 min'], 'freshPill' => ['k1', 'Live · fresh'], 'pillCountedOn' => 'Live']));
        self::assertSame('puzzle v2', $same['text']);
        self::assertSame(['Live', true], [$same['pill'], $same['pillKept']]);

        $changed = $this->after($this->harness(['scenario' => 'shown-again', 'pill' => ['k1', 'in 1 min'], 'freshPill' => ['k2', 'in 3 h'], 'pillCountedOn' => 'Live']));
        self::assertSame(['in 3 h', false], [$changed['pill'], $changed['pillKept']]);
    }

    public function testAPageShownAgainIsNotFetchedTwiceOrWhenItShouldNotBe(): void
    {
        // Fetched a moment ago (a tab switched away and straight back): nothing to bring
        self::assertSame([], $this->harness(['scenario' => 'shown-again', 'age' => 1000])['requests']);

        // Rapid switching: one request, the next showings are within the threshold of it
        self::assertCount(1, $this->list($this->harness(['scenario' => 'shown-again', 'shows' => 3, 'between' => 60, 'hiddenFor' => 1050]), 'requests'));

        // Something open over the page (a modal, the search): not under the player's eyes now
        self::assertSame([], $this->harness(['scenario' => 'shown-again', 'overlay' => true])['requests']);

        // Turbo's own visit proposed on the same event (pwa-lifecycle's reload after 15 minutes hidden): that one brings it
        self::assertSame([], $this->harness(['scenario' => 'shown-again', 'visitProposed' => true])['requests']);

        // Only hidden: nothing
        self::assertSame([], $this->harness(['scenario' => 'shown-again', 'staysHidden' => true])['requests']);

        // A screen pushed or popped in the same tab: its WebView is hidden only for the moment it moves - the visit brings
        // the page
        self::assertSame([], $this->harness(['scenario' => 'shown-again', 'hiddenFor' => 50])['requests']);
        self::assertSame([], $this->harness(['scenario' => 'shown-again', 'visitFirst' => true])['requests']);
    }

    /**
     * The Android shell with `shown-again`: every tab's WebView stays `visible` to its page and all turn visible together
     * when the app comes back - only the shell's event (its tab selected, the app back in front) counts there
     */
    public function testTheAndroidShellSaysWhenItsTabIsShownAgain(): void
    {
        $result = $this->harness(['scenario' => 'shown-again', 'shell' => 'android', 'shellSays' => true, 'notices' => self::BANNER, 'freshNotices' => '']);

        self::assertSame(0, $result['afterVisibilityOnly'], 'the WebView\'s own visibility is not its word');
        self::assertCount(1, $this->list($result, 'requests'), 'the shell\'s event: one refresh');
        self::assertFalse($this->after($result)['banner']);

        // Without the event (a hidden tab's page when the app comes back): nothing
        self::assertSame([], $this->harness(['scenario' => 'shown-again', 'shell' => 'android'])['requests']);

        // The app back in front: the shell's word comes on the activity's start, before the WebView is visible again - it
        // counts once the page is visible
        $foreground = $this->harness(['scenario' => 'shown-again', 'shell' => 'android', 'shellSaysWhileHidden' => true]);
        self::assertSame(0, $foreground['whileHidden']);
        self::assertCount(1, $this->list($foreground, 'requests'));
    }

    /**
     * What sends a copy after Back to Turbo's own replace visit never reloads a live page shown again (typed text in a
     * component, a blip): a deploy's new assets, a 404, a redirect - the account notices only
     */
    public function testAPageShownAgainIsNeverReloadedByTurbo(): void
    {
        foreach ([['freshAssetsChanged' => true], ['freshStatus' => 404]] as $case) {
            $result = $this->harness(['scenario' => 'shown-again', 'notices' => self::BANNER, 'freshNotices' => '', ...$case]);
            $label = (string) json_encode($case);

            self::assertSame([], array_column($this->list($result, 'log'), 'event'), "{$label}: no visit");
            self::assertCount(1, $this->list($result, 'noticeRequests'), "{$label}: the notices instead");
            $after = $this->after($result);
            self::assertSame(['puzzle v1', false], [$after['text'], $after['banner']], $label);
        }
    }

    /**
     * The puzzle database with a filter in its address comes with its list as a placeholder. Under the id of the copy's list
     * (PuzzlesPopularViewTest) the rows stay where they are over the refresh; under another one, a copy from before a deploy,
     * the list is loaded anew, never left empty
     */
    public function testAListTheFreshPageHasOnlyAsAPlaceholderKeepsItsRows(): void
    {
        $list = '<ul><li data-row="alice" id="r-alice">Alice</li><li data-row="bob" id="r-bob">Bob</li></ul>';
        $start = ['scenario' => 'placeholder', 'start' => 'live', 'real' => true, 'list' => $list];

        self::assertSame(
            ['fewest' => 2, 'rows' => 2, 'sameRow' => true, 'times' => 'times v3', 'page' => 'puzzle v2', 'components' => 1],
            $this->harness([...$start, 'freshId' => 'live-1'])['placeholder'],
        );
        self::assertSame(
            ['fewest' => 0, 'rows' => 2, 'sameRow' => false, 'times' => 'times v3', 'page' => 'puzzle v2', 'components' => 1],
            $this->harness([...$start, 'freshId' => 'puzzle-search'])['placeholder'],
        );
    }

    /**
     * A player's results: "Show more" put rows in by script and told the component its size. The same list drawn again has them all;
     * a copy kept for Back too, quietly, with what was open and at the row that was looked at; another list starts from its top.
     * Every row is compared with the server's, in the copy and in a page that is drawn or shown again: one that is still there stays the
     * same element, also far down where only the script put rows, one that is gone goes, a new one comes in at its place
     */
    public function testAListGrownByAScriptKeepsItsRowsOverARefresh(): void
    {
        $lists = $this->harness(['scenario' => 'grown-list', 'start' => 'live', 'real' => true])['growing'];
        $rows = static fn (string $version, int $to): array => array_map(static fn (int $row): string => "{$row} {$version}", range(1, $to));

        $ids = static fn (int ...$rows): array => array_map(static fn (int $row): string => "solo-{$row}", $rows);

        self::assertSame([
            'grown' => ['rows' => $rows('v1', 4), 'sent' => [], 'y' => 0],
            'drawnAgain' => ['rows' => $rows('v3', 4), 'sent' => [['limit' => 4]], 'y' => 0, 'same' => $ids(1, 2, 3, 4)],
            'shownAgain' => ['rows' => ['0 v3', '1 v3', '2 v3', '3 v3', '4 v3', '6 v3'], 'sent' => [['limit' => 6]], 'y' => 0, 'same' => $ids(1, 2, 3, 4, 6)],
            'cameBack' => ['rows' => $rows('v3', 8), 'sent' => [['limit' => 8]], 'y' => 900, 'quiet' => [true], 'open' => true, 'text' => 'puzzle v2'],
            'changed' => [
                'rows' => ['0 v3', '1 v3', '2 v3', '3 v3', '4 v3', '5 v3', '6 v3', '7 v3', '8 v3', '10 v3'],
                'sent' => [['limit' => 10]],
                'copy' => 10,
                'same' => $ids(1, 2, 3, 4, 5, 6, 7, 8, 10),
            ],
            'filtered' => ['rows' => $rows('v3', 2), 'sent' => [['limit' => 12, 'category' => 'pair']], 'y' => 500],
        ], $lists);
    }

    /**
     * Why the B pages' rows carry ids (RefreshedPageRowIdsTest pins that they do): a row that arrives above is inserted,
     * and the row the player looked at keeps its node and its content - without ids Idiomorph (Turbo's outside a
     * component, the library's own inside one) rewrites every row by its position
     */
    public function testRowsWithIdsKeepTheirNodesWhenARowArrivesAbove(): void
    {
        $rows = static fn (bool $ids, bool $above): string => '<ul>'
            . ($above ? '<li data-row="carol"' . ($ids ? ' id="r-carol"' : '') . '>Carol</li>' : '')
            . '<li data-row="alice"' . ($ids ? ' id="r-alice"' : '') . '>Alice</li>'
            . '<li data-row="bob"' . ($ids ? ' id="r-bob"' : '') . '>Bob</li></ul>';

        foreach (['outside' => [], 'inside a Live Component' => ['start' => 'live', 'real' => true]] as $where => $start) {
            $key = static fn (bool $ids): array => $where === 'outside'
                ? ['extraMain' => $rows($ids, false), 'freshExtraMain' => $rows($ids, true)]
                : ['list' => $rows($ids, false), 'freshList' => $rows($ids, true)];

            $keyed = $this->harness(['scenario' => 'row-identity', ...$start, ...$key(true)]);
            self::assertSame(['Carol', 'Alice', 'Bob'], $keyed['order'], $where);
            self::assertSame([['mark' => 'alice', 'text' => 'Alice', 'connected' => true], ['mark' => 'bob', 'text' => 'Bob', 'connected' => true]], $keyed['rows'], "{$where}: with ids every row keeps its node");

            $positional = $this->harness(['scenario' => 'row-identity', ...$start, ...$key(false)]);
            self::assertSame(['Carol', 'Alice', 'Bob'], $positional['order'], $where);
            self::assertSame('Carol', $this->list($positional, 'rows')[0]['text'], "{$where}: without ids the first row's node is rewritten");
        }
    }

    public function testAnOpenMenuKeepsThePageAsItIs(): void
    {
        self::assertSame([], $this->harness(['scenario' => 'shown-again', 'menu' => true])['requests']);
    }

    public function testWhatThePlayerTypedOnAPageShownAgainIsKept(): void
    {
        $after = $this->after($this->harness(['scenario' => 'shown-again', 'typed' => true]));

        self::assertSame(['typed', 'puzzle v2'], [$after['note'], $after['text']]);
    }

    /**
     * Any other page (a form, the puzzle list, a page that marks something read) is never fetched again: only its
     * account notices come, from native_account_notices, with the page as the banner's way back.
     */
    public function testAnyOtherPageShownAgainGetsOnlyItsAccountNotices(): void
    {
        $result = $this->harness(['scenario' => 'shown-again', 'start' => 'c', 'notices' => self::BANNER, 'freshNotices' => '', 'typed' => true]);

        self::assertSame([], $result['requests'], 'the page itself is not fetched');
        self::assertSame([['path' => '/native/en/account-notices', 'return' => '/en/puzzle/1']], $result['noticeRequests']);
        $after = $this->after($result);
        self::assertSame([false, 'list v1', 'typed'], [$after['banner'], $after['text'], $after['note']]);

        // A banner that came meanwhile (an address that bounced) shows up the same way
        $came = $this->harness(['scenario' => 'shown-again', 'start' => 'c', 'notices' => '', 'freshNotices' => self::BANNER]);
        self::assertTrue($this->after($came)['banner']);

        // A page without the region (an older layout): nothing is asked
        self::assertSame([], $this->harness(['scenario' => 'shown-again', 'start' => 'c'])['noticeRequests']);
    }

    public function testAKeptClassACopyGetsItsAccountNoticesOnBack(): void
    {
        $result = $this->harness(['scenario' => 'class-a', 'start' => 'a', 'notices' => self::BANNER, 'freshNotices' => '', 'age' => 60000]);

        self::assertSame([], $result['requests'], 'the copy itself is not fetched');
        self::assertCount(1, $this->list($result, 'noticeRequests'));
        self::assertFalse($this->after($result)['banner']);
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
        $result = ScriptHarnessProcess::run(self::HARNESS, $input);
        self::assertIsArray($result);

        /** @var array<string, mixed> $result */
        return $result;
    }
}
