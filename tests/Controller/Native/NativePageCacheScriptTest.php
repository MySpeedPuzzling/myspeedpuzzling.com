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
        . '<div id="answer" class="collapse show">an open answer</div><p class="ls-words show-more-late">This did not load.</p><div id="toast-container"><div class="toast show">t</div></div>'
        // A full Times board's announcer after a reveal (focus the first new row, a live region): said once
        . '<div id="times-board-announcer"><div hidden data-controller="leaderboard-window" data-leaderboard-window-focus-value="row-2"></div></div>'
        . '<div id="leaderboard-window-live" class="visually-hidden" role="status" aria-live="polite">Rows 3-8</div>'
        // The player card, open and still loading: the player leaves through it (players_card_controller.js)
        . '<div class="players-card-layer" data-turbo="true"><turbo-frame id="player-card" aria-busy="true"></turbo-frame></div>';

    private const array SAVED = [
        'scenario' => 'saved',
        'cacheControl' => 'no-preview',
        'module' => true,
        'leadsTo' => '/en/faq',
        'fetchedBody' => '<div id="toast-container"></div>',
        'answerBody' => '<div data-flash="stays">Paid</div><div id="toast-container"><div data-flash="success">Saved</div></div>',
    ];

    private const array ANDROID = [...self::SAVED, 'throughTheApp' => true, 'keptAnswer' => true];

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
     * assets/native_handed_message.js: the message of a form that leads back to the screen before is only in the answer the
     * app throws away
     */
    public function testAMessageAfterAFormReachesThePageThatComesBack(): void
    {
        $saved = self::SAVED;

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
     * assets/native_kept_answer.js: Hotwire Android sends the page a form leads to through the app and back; the app is
     * asked without it, and the visit it starts gets it back. The page, its message and the requests stay as they were
     */
    public function testThePageAFormLeadsToDoesNotGoThroughTheApp(): void
    {
        $without = $this->harness([...self::SAVED, 'throughTheApp' => true]);
        self::assertGreaterThan(300, $without['sentLength'], 'the harness shows the fault: the whole page goes to the app');

        foreach ([[], ['registersLater' => true], ['startsAfter' => 9000], ['startsAfter' => 300000, 'hiddenFor' => 299000]] as $case) {
            $with = $this->harness([...self::ANDROID, ...$case]);
            $what = json_encode($case, JSON_THROW_ON_ERROR);

            foreach (['text', 'messages', 'messagesLater', 'requested'] as $same) {
                self::assertSame($without[$same], $with[$same], "{$same} {$what}");
            }

            self::assertSame(['answer', ['Paid', 'Saved'], ['/en/save']], [$with['text'], $with['messages'], $with['requested']], $what);
            self::assertSame('', $with['heldAfterwards'], 'freed once it is shown');
        }

        // What crosses does not grow with the page; a very long one is loaded again, and says its message all the same
        $short = $this->harness(self::ANDROID)['sentLength'];
        self::assertLessThan(100, $short);

        foreach ([4_000_000 => ['answer', ['/en/save']], 6_000_000 => ['/en/faq fetched', ['/en/save', '/en/faq']]] as $length => [$text, $requested]) {
            $long = $this->harness([...self::ANDROID, 'answerLength' => $length]);
            self::assertSame([$short, $text, $requested], [$long['sentLength'], $long['text'], $long['requested']], (string) $length);
            self::assertSame([['Paid', 'Saved'], []], [$long['messages'], $long['messagesLater']], (string) $length);
        }
    }

    /**
     * Whatever goes wrong with the kept page: the visit loads it as any other page, the form is sent once, and the message
     * is said once - where it belongs
     */
    public function testWithoutTheKeptPageTheVisitLoadsIt(): void
    {
        // The app began the visit after the page was let go
        $late = $this->harness([...self::ANDROID, 'startsAfter' => 11000]);
        self::assertSame(['/en/faq fetched', ['Paid', 'Saved'], [], ['/en/save', '/en/faq']], [$late['text'], $late['messages'], $late['messagesLater'], $late['requested']]);

        // Another address: that page, and nothing said on it - only on the message's own, opened later
        $elsewhere = $this->harness([...self::ANDROID, 'wanders' => true]);
        self::assertSame(['/en/hub fetched', [], ['Paid', 'Saved'], ['/en/save', '/en/hub']], [$elsewhere['text'], $elsewhere['messages'], $elsewhere['messagesLater'], $elsewhere['requested']]);

        // Another person signed in meanwhile, in another tab: never the first one's page or message
        foreach ([0, 11000] as $startsAfter) {
            $person = $this->harness([...self::ANDROID, 'anotherViewer' => 'p2', 'startsAfter' => $startsAfter]);
            self::assertSame(['/en/faq fetched', [], ['/en/save', '/en/faq']], [$person['text'], $person['messages'], $person['requested']]);
        }

        // The app was ended and started again in between: a new document knows of nothing and loads the page
        $restarted = $this->harness(['scenario' => 'forward-revisit', 'cacheControl' => 'no-preview', 'module' => true, 'keptAnswer' => true, 'throughTheApp' => true]);
        self::assertSame(['/en/faq'], $this->paths($restarted, 'requests'));

        // Used once: the same page opened again is a new one
        $again = $this->harness([...self::ANDROID, 'opensAgain' => true]);
        self::assertSame(['answer', '/en/faq fetched', []], [$again['text'], $again['textAgain'], $again['messagesAgain']]);

        // The app never began the visit, and opens the page long after: a new one, without the old message
        $never = $this->harness([...self::ANDROID, 'neverStarts' => 700000, 'opensAgain' => true]);
        self::assertSame(['/en/faq fetched', []], [$never['textAgain'], $never['messagesAgain']]);
    }

    /**
     * android/app/src/main/assets/js/answer_stays_in_page.js: from Android 1.5.0 on the app itself never sends the page through
     * its main thread, whatever the website's script does
     */
    public function testTheAppKeepsThePageWithoutTheWebsitesScript(): void
    {
        // A website without the script of its own, as before December 2026
        $app = [...self::SAVED, 'throughTheApp' => true, 'handedMessage' => true, 'appKeepsAnswer' => true];

        $kept = $this->harness($app);
        self::assertLessThan(100, $kept['sentLength']);
        self::assertSame(['answer', ['Paid', 'Saved'], [], ['/en/save'], ''], [$kept['text'], $kept['messages'], $kept['messagesLater'], $kept['requested'], $kept['heldAfterwards']]);

        // The form leads to its own page: Hotwire loads it at once and only tells the app
        $itself = $this->harness([...$app, 'leadsTo' => '/en/edit']);
        self::assertLessThan(100, $itself['sentLength']);
        self::assertSame(['answer', ['Paid', 'Saved'], ['/en/save']], [$itself['text'], $itself['messages'], $itself['requested']]);

        $loadedAgain = [
            'too long' => ['answerLength' => 6_000_000],
            'too late' => ['startsAfter' => 11000],
            'back to the screen before' => ['goesBackTo' => '/en/faq'],
        ];

        foreach ($loadedAgain as $why => $case) {
            $asked = $this->harness([...$app, ...$case]);
            self::assertLessThan(100, $asked['sentLength'], $why);
            self::assertSame(['/en/faq fetched', ['/en/save', '/en/faq']], [$asked['text'], $asked['requested']], $why);
        }

        self::assertSame(['Paid', 'Saved'], $this->harness([...$app, 'goesBackTo' => '/en/faq'])['messages']);

        $elsewhere = $this->harness([...$app, 'wanders' => true]);
        self::assertSame(['/en/hub fetched', []], [$elsewhere['text'], $elsewhere['messages']]);

        $again = $this->harness([...$app, 'opensAgain' => true]);
        self::assertSame(['answer', '/en/faq fetched', []], [$again['text'], $again['textAgain'], $again['messagesAgain']]);

        $restarted = $this->harness(['scenario' => 'forward-revisit', 'cacheControl' => 'no-preview', 'module' => true, 'throughTheApp' => true, 'appKeepsAnswer' => true]);
        self::assertSame(['/en/faq'], $this->paths($restarted, 'requests'));
    }

    /** Together the website's script does its work as without the app's: it lies around it and takes the page first */
    public function testTheAppsScriptTakesNothingFromTheWebsites(): void
    {
        foreach ([[], ['goesBackTo' => '/en/faq'], ['first' => '/en/hub', 'startsAfter' => 500], ['startsAfter' => 11000], ['answerLength' => 6_000_000], ['saidElsewhere' => true], ['anotherViewer' => 'p2']] as $case) {
            $website = $this->harness([...self::ANDROID, 'registersLater' => true, ...$case]);
            $both = $this->harness([...self::ANDROID, 'appKeepsAnswer' => true, ...$case]);

            foreach (['sentLength', 'text', 'messages', 'messagesLater', 'requested', 'heldAfterwards'] as $same) {
                self::assertSame($website[$same] ?? null, $both[$same] ?? null, $same . ' ' . json_encode($case, JSON_THROW_ON_ERROR));
            }
        }
    }

    /**
     * The app shows another screen first (the one under a sheet, a page from a notification), or opens the page in another
     * tab than the form's, a web view of its own: the text is gone, its message is said on that page, there and once
     */
    public function testTheMessageWaitsForItsPageInAnyWebView(): void
    {
        $first = $this->harness([...self::ANDROID, 'first' => '/en/hub', 'startsAfter' => 500]);
        self::assertSame(['/en/faq fetched', ['Paid', 'Saved'], [], ['/en/save', '/en/hub', '/en/faq']], [$first['text'], $first['messages'], $first['messagesLater'], $first['requested']]);

        $stored = $first['stored'];
        self::assertIsString($stored);
        self::assertStringNotContainsString('answer', str_replace('isFormsAnswer', '', $stored), 'the words only, never the page');

        $otherTab = [...self::SAVED, 'scenario' => 'forward-revisit', 'throughTheApp' => true, 'keptAnswer' => true, 'stored' => $stored];
        $tab = $this->harness($otherTab);
        self::assertSame([['Paid', 'Saved'], null], [$tab['messages'], $tab['storedAfterwards']]);

        $wrongPage = $this->harness([...$otherTab, 'first' => '/en/hub']);
        self::assertSame([[], ['Paid', 'Saved']], [$wrongPage['messagesFirst'], $wrongPage['messages']], 'never on another page');

        $person = $this->harness([...$otherTab, 'anotherViewer' => 'p2']);
        self::assertSame([], $person['messages']);

        $old = $this->harness([...$otherTab, 'stored' => (string) preg_replace('/"until":\\d+/', '"until":1', $stored)]);
        self::assertSame([[], null], [$old['messages'], $old['storedAfterwards']]);

        // Said there: the form's own web view does not say it again
        $said = $this->harness([...self::ANDROID, 'saidElsewhere' => true]);
        self::assertSame(['/en/faq fetched', [], []], [$said['text'], $said['messages'], $said['messagesLater']]);
    }

    /** The form leads back to the screen before: Android loads that page again, and the message is said there */
    public function testAMessageReachesThePageAndroidGoesBackTo(): void
    {
        $back = $this->harness([...self::ANDROID, 'goesBackTo' => '/en/faq']);
        self::assertSame(['/en/faq fetched', ['Paid', 'Saved'], [], ['/en/save', '/en/faq']], [$back['text'], $back['messages'], $back['messagesLater'], $back['requested']]);

        $long = $this->harness([...self::ANDROID, 'goesBackTo' => '/en/faq', 'answerLength' => 6_000_000]);
        self::assertSame(['/en/faq fetched', ['Paid', 'Saved'], []], [$long['text'], $long['messages'], $long['messagesLater']]);

        $picture = $this->harness([...self::ANDROID, 'goesBackTo' => '/en/faq', 'picture' => true, 'module' => false, 'cacheControl' => 'cache']);
        self::assertSame(['the picture', ['Paid', 'Saved']], [$picture['text'], $picture['messages']]);

        foreach ([['answerViewer' => 'p2'], ['answerViewer' => ''], ['startsAfter' => 61000]] as $case) {
            $not = $this->harness([...self::ANDROID, 'goesBackTo' => '/en/faq', ...$case]);
            self::assertSame(['/en/faq fetched', [], []], [$not['text'], $not['messages'], $not['messagesLater']], json_encode($case, JSON_THROW_ON_ERROR));
        }

        // The list was searched
        $list = $this->harness([...self::ANDROID, 'leadsTo' => '/en/list', 'goesBackTo' => '/en/list', 'searched' => true, 'address' => true]);
        self::assertSame(['/en/list?search=x', ['Paid', 'Saved'], []], [$list['address'], $list['messages'], $list['messagesLater']]);

        // The form led to the collection with the mark (NativePathConfiguration::AFTER_FORM), the app goes back to it without -
        // loaded again, never the copy from before the save
        $marked = $this->harness([...self::ANDROID, 'leadsTo' => '/en/list?added=1', 'goesBackTo' => '/en/list', 'asksWithSearch' => '/en/list']);
        self::assertSame(['/en/list fetched', '/en/list', ['Paid', 'Saved'], []], [$marked['text'], $marked['address'], $marked['messages'], $marked['messagesLater']]);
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

        // The form led to it with the mark of the apps (NativePathConfiguration::AFTER_FORM)
        $marked = $this->harness([...$ios, 'leadsTo' => '/en/list?added=1', 'asksWithSearch' => '/en/list']);
        self::assertSame(['/en/list fetched', '/en/list', ['Saved'], []], [$marked['text'], $marked['address'], $marked['messages'], $marked['messagesLater']]);

        $app = (string) file_get_contents(__DIR__ . '/../../../assets/app.js');
        self::assertGreaterThan(strpos($app, 'installNativeBackAddress(Turbo'), strpos($app, 'installNativeHandedMessage(Turbo'));
        self::assertGreaterThan(strpos($app, 'installNativeBackAddress(Turbo'), strpos($app, 'installNativeKeptAnswer(Turbo'));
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
        foreach (['modal', 'search', 'busy', 'show-more', 'date-picker', 'typed'] as $what) {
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
        self::assertSame(0, $this->value($restored, 'didNotLoad'), 'its "Try again" does nothing in the copy');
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
