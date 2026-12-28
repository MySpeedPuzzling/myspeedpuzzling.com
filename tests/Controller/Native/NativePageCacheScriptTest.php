<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Tests\ScriptHarnessProcess;

/**
 * The apps' page cache rules (assets/native_page_cache.js, docs/features/mobile-apps/native-chrome.md "Page cache") on
 * the real Turbo of node_modules in jsdom, driven the way both Hotwire Native adapters drive a visit
 * (tests/native-page-cache-harness.mjs). It also pins the Turbo internals the module relies on: a Turbo upgrade that
 * moves them fails here first (the module then drops every copy at each visit - fresh, never stale). One node process
 * for the class, each scenario in a fresh window with a fresh Turbo on a virtual clock (ScriptHarnessProcess).
 */
final class NativePageCacheScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/../../native-page-cache-harness.mjs';
    private const string FIRST_BODY = '<div class="container mt-3" role="status" data-flash="success"><div class="notice">Saved</div></div>'
        . '<div class="dropdown"><button data-bs-toggle="dropdown" class="show" aria-expanded="true">More</button>'
        . '<ul class="dropdown-menu show" data-bs-popper="static" style="position: absolute; inset: 0px auto auto 0px; transform: translate(0px, 40px);"><li>x</li></ul></div>'
        . '<div class="dropdown"><ul class="dropdown-menu action-list" popover="manual" data-closing><li class="action-list-head">x</li></ul><div class="action-list-shade" popover="manual"></div></div>'
        . '<div id="answer" class="collapse show">an open answer</div><div id="toast-container"><div class="toast show">t</div></div>'
        // A full Times board's announcer after a reveal (focus the first new row, a live region): said once
        . '<div id="times-board-announcer"><div hidden data-controller="leaderboard-window" data-leaderboard-window-focus-value="row-2"></div></div>'
        . '<div id="leaderboard-window-live" class="visually-hidden" role="status" aria-live="polite">Rows 3-8</div>'
        // The player card, open and still loading: the player leaves through it (players_card_controller.js)
        . '<div class="players-card-layer" data-turbo="true"><turbo-frame id="player-card" aria-busy="true"></turbo-frame></div>';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    public function testTurboIsTheVersionTheRulesWereWrittenFor(): void
    {
        /** @var array{version: string} $package */
        $package = json_decode((string) file_get_contents(__DIR__ . '/../../../node_modules/@hotwired/turbo/package.json'), true, flags: JSON_THROW_ON_ERROR);

        // Upgrading Turbo: re-read Navigator.startVisit, Visit.loadCachedSnapshot / getCachedSnapshot, PageView.cacheSnapshot
        // and LRUCache (entries, keys, put), run this test, then walk the page cache on both shells (native-chrome.md)
        self::assertSame('8.0.23', $package['version']);
    }

    /**
     * Hotwire iOS #276: a visit that already carries a response (a GET form's answer) to a URL with a copy shows the
     * copy and never completes. Reproduced with a previewable copy and without the module; the module prevents it, and a
     * class A copy (`no-preview`) never meets such a visit anyway.
     */
    public function testAVisitWithAResponseNeverShowsACopy(): void
    {
        $bug = $this->harness(['scenario' => 'visit-with-response', 'cacheControl' => 'cache', 'module' => false]);
        self::assertSame(['/en/faq'], $this->paths($bug, 'cachedBefore'));
        self::assertSame(['started', 'rendered'], array_column($this->log($bug), 'event'), 'the harness reproduces #276: no completion');
        self::assertSame('faq v1', $this->log($bug)[1]['text'], 'the stale copy instead of the answer');

        foreach ([['cache', true], ['no-preview', true], ['no-preview', false]] as [$cacheControl, $module]) {
            $result = $this->harness(['scenario' => 'visit-with-response', 'cacheControl' => $cacheControl, 'module' => $module]);
            self::assertSame(['started', 'rendered', 'completed'], array_column($this->log($result), 'event'), "{$cacheControl}, module: " . var_export($module, true));
            self::assertFalse($this->log($result)[0]['hasCachedSnapshot']);
            self::assertSame('faq v2', $this->log($result)[2]['text']);
        }
    }

    /**
     * assets/native_handed_message.js: the message of a form that leads back to the screen before is only in the answer
     * Android throws away
     */
    public function testAMessageAfterAFormReachesThePageThatComesBack(): void
    {
        $saved = [
            'scenario' => 'saved',
            'cacheControl' => 'no-preview',
            'module' => true,
            'leadsTo' => '/en/faq',
            'fetchedBody' => '<div id="toast-container"></div>',
            'answerBody' => '<div data-flash="stays">Paid</div><div id="toast-container"><div data-flash="success">Saved</div></div>',
        ];

        $without = $this->harness([...$saved, 'goesBackTo' => '/en/faq', 'handedMessage' => false]);
        self::assertSame(['/en/faq fetched', []], [$without['text'], $without['messages']], 'the harness shows the fault: the page is new, the message gone');

        $back = $this->harness([...$saved, 'goesBackTo' => '/en/faq', 'handedMessage' => true]);
        self::assertSame(['/en/faq fetched', ['Paid', 'Saved'], []], [$back['text'], $back['messages'], $back['messagesLater']], 'said once, on the page that came back');

        // A slow network: the time counts from the whole answer, not from its head
        $slow = $this->harness([...$saved, 'goesBackTo' => '/en/faq', 'handedMessage' => true, 'slowBody' => 9000]);
        self::assertSame(['/en/faq fetched', ['Paid', 'Saved'], []], [$slow['text'], $slow['messages'], $slow['messagesLater']]);

        // The page comes back from its kept copy, nothing is loaded: said once as well. (native_page_cache.js drops the
        // copies on every form, so this needs Turbo's own cache)
        $picture = $this->harness([...$saved, 'goesBackTo' => '/en/faq', 'handedMessage' => true, 'picture' => true, 'module' => false, 'cacheControl' => 'cache']);
        self::assertSame(['the picture', ['Paid', 'Saved']], [$picture['text'], $picture['messages']]);

        // Signed out or another account in between, and a visit long after: never said
        foreach ([['answerViewer' => 'p2'], ['answerViewer' => ''], ['late' => 6000]] as $case) {
            $not = $this->harness([...$saved, 'goesBackTo' => '/en/faq', 'handedMessage' => true, ...$case]);
            self::assertSame(['/en/faq fetched', [], []], [$not['text'], $not['messages'], $not['messagesLater']], json_encode($case, JSON_THROW_ON_ERROR));
        }

        // iOS first starts a visit with the answer, for a screen that never appears, then goes back - before that visit has
        // ended or just after
        foreach ([0, 200] as $iosPopsAfter) {
            $ios = [...$saved, 'goesBackTo' => '/en/faq', 'iosPopsAfter' => $iosPopsAfter];
            $without = $this->harness([...$ios, 'handedMessage' => false]);
            self::assertSame(['/en/faq fetched', []], [$without['text'], $without['messages']], 'the fault on iOS');

            $back = $this->harness([...$ios, 'handedMessage' => true]);
            self::assertSame(['/en/faq fetched', ['Paid', 'Saved'], []], [$back['text'], $back['messages'], $back['messagesLater']], "iOS after {$iosPopsAfter} ms");
        }

        // The same page loaded again later (a refresh): it was said already
        $refreshed = $this->harness([...$saved, 'goesBackTo' => '/en/faq', 'iosPopsAfter' => 2000, 'handedMessage' => true]);
        self::assertSame(['/en/faq fetched', [], []], [$refreshed['text'], $refreshed['messages'], $refreshed['messagesLater']]);

        // The answer itself is shown: it says it, and nothing is added
        $shown = $this->harness([...$saved, 'goesBackTo' => null, 'handedMessage' => true]);
        self::assertSame(['answer', ['Paid', 'Saved'], []], [$shown['text'], $shown['messages'], $shown['messagesLater']]);

        // Another page came instead: the message is not said there, nor later
        $elsewhere = $this->harness([...$saved, 'leadsTo' => '/en/faq', 'goesBackTo' => '/en/faq', 'wanders' => true, 'handedMessage' => true]);
        self::assertSame(['/en/hub fetched', [], []], [$elsewhere['text'], $elsewhere['messages'], $elsewhere['messagesLater']]);
    }

    /**
     * The form was opened from a searched list: Back brings the search (native_back_address.js) and the message. The message
     * goes by the address the shell asks for, so it is installed after the script that puts the search into it
     */
    public function testAMessageAfterAFormReachesASearchedList(): void
    {
        $back = $this->harness([
            'scenario' => 'saved',
            'cacheControl' => 'no-preview',
            'module' => true,
            'leadsTo' => '/en/list',
            'goesBackTo' => '/en/list',
            'searched' => true,
            'address' => true,
            'handedMessage' => true,
            'fetchedBody' => '<div id="toast-container"></div>',
            'answerBody' => '<div id="toast-container"><div data-flash="success">Saved</div></div>',
        ]);
        self::assertSame(['/en/list fetched', '/en/list?search=x', ['Saved'], []], [$back['text'], $back['address'], $back['messages'], $back['messagesLater']]);

        // iOS begins with the answer and then asks for the list with the search it was left with; another list never says it
        $ios = [
            'scenario' => 'saved',
            'cacheControl' => 'no-preview',
            'module' => true,
            'leadsTo' => '/en/list',
            'goesBackTo' => '/en/list',
            'iosPopsAfter' => 0,
            'handedMessage' => true,
            'fetchedBody' => '<div id="toast-container"></div>',
            'answerBody' => '<div id="toast-container"><div data-flash="success">Saved</div></div>',
        ];

        foreach (['/en/list' => ['Saved'], '/en/list?search=x' => ['Saved'], '/en/other-list?search=x' => [], '/en/list/2?search=x' => []] as $asked => $messages) {
            $back = $this->harness([...$ios, 'asksWithSearch' => $asked]);
            self::assertSame([$asked, $messages], [$back['address'], $back['messages']]);
        }

        $app = (string) file_get_contents(__DIR__ . '/../../../assets/app.js');
        self::assertGreaterThan(strpos($app, 'installNativeBackAddress(Turbo'), strpos($app, 'installNativeHandedMessage(Turbo'));
    }

    public function testARedirectToThePageJustLeftRendersTheAnswer(): void
    {
        foreach (['cache', 'no-preview'] as $cacheControl) {
            $result = $this->harness(['scenario' => 'redirect-to-page-left', 'cacheControl' => $cacheControl, 'module' => true]);
            $followed = array_values(array_filter($this->log($result), static fn (array $entry): bool => $entry['path'] === '/en/faq'));

            self::assertSame(['proposed', 'started', 'rendered', 'completed'], array_column($followed, 'event'), $cacheControl);
            self::assertTrue($followed[0]['withResponse']);
            self::assertFalse($followed[1]['hasCachedSnapshot'], 'the copy of the page left was dropped before the redirect target started');
            self::assertSame('faq v2', $followed[3]['text']);
        }
    }

    public function testBackShowsTheCopyWithoutARequest(): void
    {
        $result = $this->harness(['scenario' => 'back', 'cacheControl' => 'no-preview', 'module' => true]);

        self::assertSame(['/en/faq'], $this->paths($result, 'cachedBefore'));
        self::assertSame([], $this->paths($result, 'requests'));
        self::assertTrue($this->log($result)[0]['hasCachedSnapshot']);
        self::assertSame(['faq v1', true], [$this->log($result)[1]['text'], $this->log($result)[1]['restored']]);
        self::assertSame('completed', $this->log($result)[2]['event']);

        $fresh = $this->harness(['scenario' => 'back', 'cacheControl' => 'no-cache', 'module' => true]);
        self::assertSame([], $this->paths($fresh, 'cachedBefore'), 'a class C page is never kept');
        self::assertSame(['/en/faq'], $this->paths($fresh, 'requests'));
    }

    /**
     * native_back_address.js: the address a script gave the list (its filters, a search) is the one Back opens and the one
     * its copy is filed under. Without it the list opened first came back with the other one's search. No screen is added:
     * as many presses of Back as before. The pages of online events stay as they are until after 28 February 2027
     */
    public function testBackOpensAListAtTheAddressItWasLeftWith(): void
    {
        $input = ['scenario' => 'back-to-a-searched-list', 'cacheControl' => 'no-preview', 'module' => true];
        $before = ['searched at /en/list', '/en/puzzle/1 fetched at /en/puzzle/1', 'searched at /en/list'];

        $faulty = $this->harness($input);
        self::assertSame($before, $faulty['seen'], 'the fault it repairs');

        $repaired = $this->harness([...$input, 'address' => true]);
        self::assertSame(['searched at /en/list?search=x', '/en/puzzle/1 fetched at /en/puzzle/1', '/en/list fetched at /en/list'], $repaired['seen']);
        self::assertSame([], $repaired['requests'], 'each from its own copy, at once as before');
        self::assertSame($faulty['screensAdded'], $repaired['screensAdded']);

        self::assertSame($before, $this->harness([...$input, 'address' => true, 'onlineEvent' => true])['seen']);
    }

    public function testAForwardVisitAlwaysLoadsThePage(): void
    {
        $result = $this->harness(['scenario' => 'forward-revisit', 'cacheControl' => 'no-preview', 'module' => true]);

        self::assertFalse($this->log($result)[0]['hasCachedSnapshot'], '`no-preview`: never a preview');
        self::assertSame(['/en/faq'], $this->paths($result, 'requests'));
        self::assertSame('/en/faq fetched', $this->log($result)[2]['text']);
    }

    public function testACopyIsUsedForTenMinutesFromThePagesArrival(): void
    {
        $young = $this->harness(['scenario' => 'age-under-cap', 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertSame([], $this->paths($young, 'requests'));
        self::assertTrue($this->log($young)[0]['hasCachedSnapshot']);

        $old = $this->harness(['scenario' => 'age-cap', 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertFalse($this->log($old)[0]['hasCachedSnapshot']);
        self::assertSame(['/en/faq'], $this->paths($old, 'requests'));

        self::assertTrue($this->harness(['scenario' => 'age-kept-across-restores', 'cacheControl' => 'no-preview', 'module' => true])['sameFetchedAt']);
    }

    public function testEveryWebViewDropsItsCopies(): void
    {
        $otherTab = $this->harness(['scenario' => 'other-webview-generation', 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertFalse($this->log($otherTab)[0]['hasCachedSnapshot'], 'another WebView saw a form or an action');
        self::assertSame(['/en/faq'], $this->paths($otherTab, 'requests'));

        $submit = $this->harness(['scenario' => 'submit-start', 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertTrue($this->value($submit, 'generationChanged'), 'any form tells the other WebViews');
        self::assertSame([], $this->paths($submit, 'cachedAfter'));
        foreach (['get' => 'a plain GET form (a visit)', 'stream-post' => 'a POST asking for a Turbo Stream'] as $submission => $what) {
            $form = $this->harness(['scenario' => 'submit-start', 'submission' => $submission, 'cacheControl' => 'no-preview', 'module' => true]);
            self::assertTrue($this->value($form, 'generationChanged'), $what);
            self::assertSame([], $this->paths($form, 'cachedAfter'), $what);
        }
        // A GET form answered with a Turbo Stream into the page (the full Times boards' "Show more" and gap row) changes
        // nothing on the server: the copies stay - and the board's own page stays current, so it is kept for Back
        foreach (['stream-get', 'stream-button'] as $submission) {
            $stream = $this->harness(['scenario' => 'submit-start', 'submission' => $submission, 'cacheControl' => 'no-preview', 'module' => true]);
            self::assertFalse($this->value($stream, 'generationChanged'), $submission);
            self::assertSame(['/en/faq'], $this->paths($stream, 'cachedAfter'), $submission);
        }

        $redirected = $this->harness(['scenario' => 'redirected-fetch', 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertSame([], $this->paths($redirected, 'cachedAfter'));

        // Android pops back to the previous screen when a redirect leads to it: that page must load fresh
        $duringRedirect = $this->harness(['scenario' => 'leave-during-redirect', 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertSame([], $this->paths($duringRedirect, 'cachedDuring'));
        self::assertSame(['/en/faq'], $this->paths($duringRedirect, 'cachedLater'), 'the next page load ends the redirect');

        $live = $this->harness(['scenario' => 'live-action', 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertSame(['/en/faq'], $this->paths($live, 'cachedAfterRead'), 'a Live Component re-render without an action keeps the copies');
        self::assertSame([], $this->paths($live, 'cachedAfterAction'));

        $viewer = $this->harness(['scenario' => 'viewer-change', 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertSame(['/en/faq'], $this->paths($viewer, 'cachedBefore'));
        self::assertSame([], $this->paths($viewer, 'cachedAfter'), 'a signed-out page drops the signed-in copies - also the page left on the way');
        self::assertSame('', $this->value($viewer, 'viewer'));
    }

    /**
     * localStorage refusing a write (full, or switched off) while reads still answer old values: the other WebViews
     * cannot be told any more, so nothing is kept from then on
     */
    public function testAFullStorageKeepsNothing(): void
    {
        $result = $this->harness(['scenario' => 'storage-full', 'cacheControl' => 'no-preview', 'module' => true]);

        self::assertNotSame([], $this->paths($result, 'cachedBefore'));
        self::assertSame([], $this->paths($result, 'cachedAfterFailure'));
        self::assertSame([], $this->paths($result, 'cachedLater'));
        self::assertFalse($this->log($result)[0]['hasCachedSnapshot']);
        self::assertSame(['/en/faq'], $this->paths($result, 'requests'));
    }

    /**
     * A Turbo without `navigator.startVisit` (an upgrade that moved it): the rules cannot guard a copy, so every page
     * tells Turbo `no-cache` itself
     */
    public function testWithoutItsHooksTheModuleKeepsNoPage(): void
    {
        $result = $this->harness(['scenario' => 'refused-install', 'cacheControl' => 'no-preview', 'module' => false]);

        self::assertFalse($this->value($result, 'installed'));
        self::assertSame('no-cache', $this->value($result, 'metaNow'));
        self::assertSame('no-cache', $this->value($result, 'metaAfterVisit'), 'every page loaded afterwards too');
        self::assertSame([], $this->paths($result, 'cachedAfter'));
    }

    /**
     * A select as the browser set it up (its first option, or the one marked selected) is no field the player changed
     */
    public function testAnUntouchedSelectDoesNotStopTheCopy(): void
    {
        $body = '<form><select name="s"><option>a</option><option>b</option></select><select name="t"><option>x</option><option selected>y</option></select></form>';

        $untouched = $this->harness(['scenario' => 'select', 'change' => false, 'firstBody' => $body, 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertSame(['/en/faq'], $this->paths($untouched, 'cachedAfter'));

        $changed = $this->harness(['scenario' => 'select', 'change' => true, 'firstBody' => $body, 'cacheControl' => 'no-preview', 'module' => true]);
        self::assertSame([], $this->paths($changed, 'cachedAfter'));
    }

    /**
     * Chromium (the Android WebView) keeps every picture whose srcset / sizes depends on the viewport - and with it the
     * whole copy - until the picture stops depending on it: each copy ever made stayed for the document's life
     * (docs/features/mobile-apps/performance.md). A copy that goes lets go of it; a kept copy and the page on screen never
     */
    public function testADroppedCopyLetsGoOfItsResponsivePictures(): void
    {
        $body = '<img src="/a.webp" srcset="/a.webp 1x, /a2.webp 2x" sizes="(min-width: 992px) 340px, 112px" alt="">';
        $result = $this->harness(['scenario' => 'dropped-copy-releases-pictures', 'cacheControl' => 'no-preview', 'module' => true, 'firstBody' => $body]);

        self::assertTrue($this->value($result, 'keptCopy'));
        self::assertTrue($this->value($result, 'restoredPage'));
        self::assertSame([], $this->paths($result, 'cachedAfterDrop'));
        self::assertSame([], $this->value($result, 'droppedCopy'));
        // The plain src would be fetched (the 1x file on a 2x / 3x phone), no src keeps the picture - measured in Chromium
        $droppedSrc = $this->value($result, 'droppedCopySrc');
        self::assertIsString($droppedSrc);
        self::assertStringStartsWith('data:image/gif;base64,', $droppedSrc);

        // With the left page's release too (app.js): Back, leave the restored page, Back again - the pictures are whole
        $twice = $this->harness(['scenario' => 'back-twice-with-left-page-release', 'cacheControl' => 'no-preview', 'module' => true, 'firstBody' => $body]);
        self::assertSame('faq v1', $this->value($twice, 'text'));
        self::assertSame(['srcset', 'sizes'], $this->value($twice, 'picture'));
        self::assertSame('/a.webp', $this->value($twice, 'pictureSrc'));
    }

    public function testNothingOpenOverAPageIsKept(): void
    {
        foreach (['modal', 'search', 'busy', 'date-picker', 'typed'] as $what) {
            $result = $this->harness(['scenario' => 'open-over-the-page', 'what' => $what, 'cacheControl' => 'no-preview', 'module' => true]);
            self::assertSame([], $this->paths($result, 'cachedBefore'), $what);
            self::assertSame(['/en/faq'], $this->paths($result, 'requests'), $what);
        }
    }

    public function testTheCopyIsCleanedNotTheLivePage(): void
    {
        $restored = $this->harness(['scenario' => 'cleaned-copy', 'cacheControl' => 'no-preview', 'module' => true, 'firstBody' => self::FIRST_BODY]);
        self::assertFalse($this->value($restored, 'menuOpen'));
        self::assertNull($this->value($restored, 'menuStyle'));
        self::assertNull($this->value($restored, 'menuPopper'));
        self::assertSame('false', $this->value($restored, 'toggleExpanded'));
        self::assertFalse($this->value($restored, 'flash'), 'a flash message says it once');
        self::assertSame(0, $this->value($restored, 'toasts'));
        self::assertSame([0, 0, true], $this->value($restored, 'announcers'), 'an announcer says it once - Back would jump to the row it focuses');
        self::assertSame(0, $this->value($restored, 'playerCard'), 'Back shows the list without the card');
        self::assertTrue($this->value($restored, 'faqAnswerOpen'), 'what the player opened stays open');

        $live = $this->harness(['scenario' => 'native-cache-of-live-page', 'cacheControl' => 'no-preview', 'module' => true, 'firstBody' => self::FIRST_BODY]);
        self::assertTrue($this->value($live, 'liveMenuOpen'), 'a tab switch leaves the live page as it was');
        self::assertTrue($this->value($live, 'liveFlash'));
        self::assertTrue($this->value($live, 'liveAnnouncer'));
        self::assertFalse($this->value($live, 'liveRestoredMark'));
        self::assertFalse($this->value($live, 'copyMenuOpen'));
        self::assertSame(3, $this->value($live, 'liveListParts'));
        self::assertSame(0, $this->value($live, 'copyListParts'), 'the list behind the dots is a closed one in the copy');
        self::assertTrue($this->value($live, 'copyRestoredMark'));
    }

    /**
     * @param array<string, mixed> $result
     * @return list<array{event: string, path: string, text: null|string, hasCachedSnapshot: null|bool, restored: null|bool, withResponse: null|bool, action: null|string}>
     */
    private function log(array $result): array
    {
        /** @var list<array<string, mixed>> $entries */
        $entries = $result['log'];
        $log = [];

        foreach ($entries as $entry) {
            $log[] = [
                'event' => is_string($entry['event'] ?? null) ? $entry['event'] : '',
                'path' => is_string($entry['path'] ?? null) ? $entry['path'] : '',
                'text' => is_string($entry['text'] ?? null) ? $entry['text'] : null,
                'hasCachedSnapshot' => is_bool($entry['hasCachedSnapshot'] ?? null) ? $entry['hasCachedSnapshot'] : null,
                'restored' => is_bool($entry['restored'] ?? null) ? $entry['restored'] : null,
                'withResponse' => is_bool($entry['withResponse'] ?? null) ? $entry['withResponse'] : null,
                'action' => is_string($entry['action'] ?? null) ? $entry['action'] : null,
            ];
        }

        return $log;
    }

    /**
     * @param array<string, mixed> $result
     * @return list<string>
     */
    private function paths(array $result, string $field): array
    {
        /** @var list<string> $paths */
        $paths = $result[$field];

        return $paths;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function value(array $result, string $field): mixed
    {
        return $result[$field] ?? null;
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
