<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Executes the real public/service-worker.js (tests/service-worker-harness.js)
 * against requests shaped like the ones browsers send, with every cache lookup
 * poisoned to answer "STALE" and the network answering "FRESH".
 *
 * ServiceWorkerRoutingTest pins HOW the v6 bug was fixed (ordering, no Accept
 * sniffing). This pins the rule itself, however the router is written next: a
 * document is never answered from a cache. v6 broke it for every real
 * navigation in Chromium and Firefox - reload, pull-to-refresh, PWA launch -
 * and because the strategy was stale-while-revalidate, people had to refresh
 * twice to see a time they had just added or a new notification: the first
 * refresh replayed the copy stored by the previous one.
 *
 * One exception, on purpose (competition toolkit C6, R-review-and-plan.md §2.7): a live result entry URL whose network
 * request failed gets the data-free offline copy `live-shell-v8` stored for it - never a copy of the real page, and
 * never while the network answers (the live entry scenarios below are fresh documents like any other).
 * ServiceWorkerLiveShellTest pins the copy itself.
 *
 * Node is part of the base image the suite runs in, locally and in CI. A
 * missing binary fails instead of skipping - a skipped guard guards nothing.
 */
final class ServiceWorkerBehaviourTest extends TestCase
{
    private const string CHROME_NAVIGATION_ACCEPT = 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7';
    private const string FIREFOX_LEGACY_NAVIGATION_ACCEPT = 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8';
    private const string SAFARI_NAVIGATION_ACCEPT = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
    private const string TURBO_VISIT_ACCEPT = 'text/html, application/xhtml+xml';
    private const string CHROME_IMAGE_ACCEPT = 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8';
    private const string NAVIGATION_FAILURE_REPORT = 'https://myspeedpuzzling.com/-/navigation-fetch-failure';
    private const string FINISH_DETECTOR = '/online-detector/1.1.0-pose-lite-1-gesture-1';

    private const string MONTH_PICTURE = '/en/my-month/picture/small/abc.jpg';
    private const string RESULT_PICTURE = '/cs/result/018d0020-0000-0000-0000-000000000101/picture/source/0123456789abcdef';

    /** @var null|array<string, array{name: string, intercepted: bool, status: null|int, body: null|string, cacheReads: list<string>, cacheWrites: list<string>, networkFetches: list<string>, reports: list<array{url: string, credentials: string, body: array<string, mixed>}>, delays: list<int>, activation: null|array{preloadEnabled: int, claimed: bool, dropped: list<string>}}> */
    private static null|array $results = null;

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDocumentRequests(): iterable
    {
        foreach (self::scenarios() as $scenario) {
            if ($scenario['expect'] === 'fresh-document') {
                yield $scenario['name'] => [$scenario['name']];
            }
        }
    }

    #[DataProvider('provideDocumentRequests')]
    public function testDocumentsAreNeverAnsweredFromACache(string $scenario): void
    {
        $result = self::answerTo($scenario);

        self::assertNotSame('STALE', $result['body'], 'The document was answered from a cache');
        self::assertSame([], $result['cacheReads'], 'Answering a document must not even consult a cache while the network works');
        self::assertSame([], $result['cacheWrites'], 'A document must never be written to a cache - it carries a name, times and admin links');

        // Not intercepting at all is as good as network-only; if it is
        // intercepted, the answer has to be the network's.
        if ($result['intercepted']) {
            self::assertSame('FRESH', $result['body']);
        }
    }

    /**
     * The positive control: proves the harness can see a cache hit at all, so
     * the assertions above cannot pass vacuously.
     */
    public function testImagesAreStillAnsweredFromTheCache(): void
    {
        $result = self::answerTo('image');

        self::assertTrue($result['intercepted']);
        self::assertSame('STALE', $result['body']);
    }

    /**
     * The one document answered from a cache: the live entry page's data-free offline copy, read from the copy's own
     * URL (never the URL asked for) only after the network failed.
     */
    public function testOfflineLiveEntryNavigationGetsOnlyTheStoredOfflineCopy(): void
    {
        $result = self::answerTo('live entry navigation offline');

        self::assertSame(['https://myspeedpuzzling.com/en/live-results-shell'], $result['cacheReads']);
        self::assertSame([], $result['cacheWrites']);
        self::assertCount(2, $result['networkFetches'], 'the network first, with its one retry');
    }

    public function testOfflineNavigationGetsTheOfflinePageNotACachedCopyOfThePage(): void
    {
        $result = self::answerTo('offline navigation');

        self::assertSame('OFFLINE', $result['body']);
        self::assertSame(['https://myspeedpuzzling.com/offline.html'], $result['cacheReads']);
    }

    /**
     * 2026-10-06: Safari rejected the first navigation after a tab sat in the
     * background ("Load failed" on a connection that had died unnoticed) and the
     * worker showed "You are offline" to somebody browsing other sites; a reload
     * worked at once. One rejection must not be the verdict.
     */
    public function testNavigationThatFailsOnceIsAskedAgainAndGetsThePage(): void
    {
        $result = self::answerTo('navigation failing once');

        self::assertSame('FRESH', $result['body']);
        self::assertSame(['https://myspeedpuzzling.com/en/hub', 'https://myspeedpuzzling.com/en/hub'], $result['networkFetches']);
        self::assertSame([500], $result['delays'], 'The retry waits a moment - a connection torn down on tab resume needs it');
        self::assertSame([], $result['cacheReads']);

        self::assertCount(1, $result['reports']);
        self::assertSame(self::NAVIGATION_FAILURE_REPORT, $result['reports'][0]['url']);
        self::assertSame('omit', $result['reports'][0]['credentials'], 'The report must not carry the session cookie');
        self::assertSame('recovered', $result['reports'][0]['body']['outcome']);
        self::assertSame('/en/hub', $result['reports'][0]['body']['page']);
        self::assertSame('TypeError: Load failed', $result['reports'][0]['body']['error']);
    }

    public function testNavigationThatFailsTwiceGetsTheOfflinePageAndIsReported(): void
    {
        $result = self::answerTo('offline navigation');

        self::assertCount(2, $result['networkFetches'], 'Exactly one retry - a device that really is offline must not wait for more');
        self::assertSame([500], $result['delays']);
        self::assertCount(1, $result['reports']);
        self::assertSame('offline-page', $result['reports'][0]['body']['outcome']);
        self::assertSame('TypeError: Load failed', $result['reports'][0]['body']['retryError']);
    }

    public function testReportNeverCarriesTheQueryString(): void
    {
        $result = self::answerTo('navigation with a token in the query failing once');

        self::assertCount(1, $result['reports']);
        self::assertSame('/en/login-link/check', $result['reports'][0]['body']['page']);
        self::assertStringNotContainsString('secret', (string) json_encode($result['reports']));
    }

    public function testDeviceThatKnowsItIsOfflineGetsTheOfflinePageWithoutWaiting(): void
    {
        $result = self::answerTo('navigation while the device knows it is offline');

        self::assertSame('OFFLINE', $result['body']);
        self::assertCount(1, $result['networkFetches']);
        self::assertSame([], $result['delays']);
        self::assertSame([], $result['reports']);
    }

    public function testAbandonedNavigationIsNotAskedAgain(): void
    {
        $result = self::answerTo('abandoned navigation');

        self::assertCount(1, $result['networkFetches']);
        self::assertSame([], $result['reports']);
    }

    /**
     * Navigation preload (2026-12-09): the browser sends the page request itself while a stopped worker starts, and
     * hands the answer over. The worker must answer with it and ask the server for nothing - a worker that fetches
     * anyway requests every page twice.
     */
    public function testNavigationIsAnsweredWithThePreloadedPageAndTheServerIsNotAskedAgain(): void
    {
        $result = self::answerTo('navigation with a preloaded answer');

        self::assertTrue($result['intercepted']);
        self::assertSame('PRELOADED', $result['body']);
        self::assertSame([], $result['networkFetches'], 'The browser already asked for the page: a fetch here is a second request for it');
        self::assertSame([], $result['cacheReads']);
        self::assertSame([], $result['cacheWrites']);
        self::assertSame([], $result['reports']);
        self::assertSame([], $result['delays']);
    }

    public function testLiveEntryNavigationIsAnsweredWithThePreloadedPageToo(): void
    {
        $result = self::answerTo('live entry navigation with a preloaded answer');

        self::assertSame('PRELOADED', $result['body']);
        self::assertSame([], $result['networkFetches']);
        self::assertSame([], $result['cacheReads'], 'The stored offline copy is not even looked at while the network answers');
    }

    /**
     * A sign-in redirect must stay a redirect: whatever the preload answered is handed over untouched.
     */
    public function testPreloadedRedirectIsPassedThrough(): void
    {
        $result = self::answerTo('navigation preloaded as a redirect');

        self::assertSame(302, $result['status']);
        self::assertSame([], $result['networkFetches']);
    }

    /**
     * `preloadResponse` resolves with undefined when the browser sent no preload (the API is there but off).
     */
    public function testNavigationWithoutAPreloadIsFetchedAsBefore(): void
    {
        $result = self::answerTo('navigation whose preload was not sent');

        self::assertSame('FRESH', $result['body']);
        self::assertCount(1, $result['networkFetches']);
        self::assertSame([], $result['reports']);
    }

    /**
     * A preload that failed is the same event as a fetch that failed (Safari's "Load failed" on a dead connection):
     * asked once more after the pause, reported as recovered.
     */
    public function testFailedPreloadIsAskedAgainOnceAndGetsThePage(): void
    {
        $result = self::answerTo('navigation whose preload failed');

        self::assertSame('FRESH', $result['body']);
        self::assertSame(['https://myspeedpuzzling.com/en/hub'], $result['networkFetches'], 'The preload was the first attempt, this is the one retry');
        self::assertSame([500], $result['delays']);
        self::assertCount(1, $result['reports']);
        self::assertSame('recovered', $result['reports'][0]['body']['outcome']);
        self::assertSame('TypeError: Load failed', $result['reports'][0]['body']['error']);
    }

    public function testFailedPreloadAndFailedRetryGetTheOfflinePageAndAreReported(): void
    {
        $result = self::answerTo('offline navigation whose preload failed');

        self::assertSame('OFFLINE', $result['body']);
        self::assertCount(1, $result['networkFetches'], 'Exactly one retry after the failed preload');
        self::assertCount(1, $result['reports']);
        self::assertSame('offline-page', $result['reports'][0]['body']['outcome']);
    }

    public function testFailedPreloadOfALiveEntryPageGetsTheStoredOfflineCopy(): void
    {
        $result = self::answerTo('offline live entry navigation whose preload failed');

        self::assertSame(['https://myspeedpuzzling.com/en/live-results-shell'], $result['cacheReads']);
        self::assertCount(1, $result['networkFetches'], 'the failed preload, then the one retry');
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideActivations(): iterable
    {
        yield 'navigation preload available' => ['activation', 1];
        yield 'the browser refuses to turn it on' => ['activation where navigation preload is refused', 1];
        yield 'no navigation preload in this browser' => ['activation without navigation preload', 0];
    }

    /**
     * Turning preload on is best effort and must never keep a new worker from taking over its pages: clients.claim()
     * still runs when the API is missing or enable() rejects.
     */
    #[DataProvider('provideActivations')]
    public function testActivationTurnsNavigationPreloadOnAndAlwaysClaimsItsPages(string $scenario, int $enableCalls): void
    {
        $activation = self::answerTo($scenario)['activation'];

        self::assertNotNull($activation);
        self::assertSame($enableCalls, $activation['preloadEnabled']);
        self::assertTrue($activation['claimed']);
    }

    /**
     * Turbo Drive visits, Turbo Frame loads and fetch() calls asking for HTML used
     * to be routed like navigations, and a network error came back as the offline
     * page with status 200: Turbo rendered it as the visited page instead of
     * falling back to a full page load, frames showed "Content missing" and the
     * first-try check pasted it into the form. They must see the error themselves.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideRequestsThatAreNotNavigations(): iterable
    {
        yield 'Turbo Drive visit' => ['Turbo Drive visit'];
        yield 'Turbo Frame load' => ['Turbo Frame load'];
        yield 'fetch() asking for HTML' => ['fetch() asking for HTML'];
        yield 'Turbo Drive visit while offline' => ['Turbo Drive visit while offline'];
    }

    #[DataProvider('provideRequestsThatAreNotNavigations')]
    public function testOnlyRealNavigationsAreIntercepted(string $scenario): void
    {
        $result = self::answerTo($scenario);

        self::assertFalse($result['intercepted'], 'Only a real navigation may be answered with the offline page');
        self::assertSame([], $result['networkFetches']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNavigations(): iterable
    {
        yield 'Chrome' => ['Chrome navigation / reload / PWA launch'];
        yield 'Safari' => ['Safari navigation'];
        yield 'iframe' => ['iframe document'];
    }

    /**
     * The positive control for the test above: the offline page and the retry
     * exist only because real navigations are still intercepted.
     */
    #[DataProvider('provideNavigations')]
    public function testRealNavigationsAreIntercepted(string $scenario): void
    {
        $result = self::answerTo($scenario);

        self::assertTrue($result['intercepted']);
        self::assertSame('FRESH', $result['body']);
        self::assertSame([], $result['reports'], 'A navigation that worked is not reported');
        self::assertSame([], $result['delays']);
    }

    /**
     * The finish detector's files (README §5.7 "Downloads" of the online
     * competitions): the worker's import() of the bundle, its importScripts()
     * of the WASM loader, its fetch() of the WASM and of the models - ~18 MB
     * the browser's HTTP cache keeps (immutable, versioned path). Requests of a
     * page's worker go through the page's service worker; buffering them in a
     * cache of its own is exactly what README §5.7 rules out.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideFinishDetectorFiles(): iterable
    {
        foreach (self::scenarios() as $scenario) {
            if (str_starts_with($scenario['name'], 'finish detector')) {
                yield $scenario['name'] => [$scenario['name']];
            }
        }
    }

    #[DataProvider('provideFinishDetectorFiles')]
    public function testTheFinishDetectorsFilesAreNotIntercepted(string $scenario): void
    {
        $result = self::answerTo($scenario);

        self::assertFalse($result['intercepted']);
        self::assertSame([], $result['cacheReads']);
        self::assertSame([], $result['cacheWrites']);
    }

    /**
     * Second line of defence: even if routing regresses and a document reaches
     * the image strategy, its HTML must not be stored.
     */
    public function testHtmlAnsweredToAnImageRequestIsNotStored(): void
    {
        self::assertSame([], self::answerTo('image answered with html')['cacheWrites']);
    }

    /**
     * The result share card drawn over the placeholder photo (photo missing, or hidden until a round starts) is
     * answered `no-store`: the next view must ask again and get the real photo once it is there - never the
     * placeholder card replayed from the image cache.
     */
    public function testAnImageTheServerSaysNotToStoreIsNotStored(): void
    {
        $result = self::answerTo('image answered no-store');

        self::assertSame([], $result['cacheWrites']);
        self::assertSame(['https://myspeedpuzzling.com/result-image/abc'], $result['networkFetches']);
    }

    public function testAnImageTheServerLetsTheBrowserKeepIsStored(): void
    {
        self::assertSame(
            ['https://myspeedpuzzling.com/result-image/abc'],
            self::answerTo('image answered private, max-age')['cacheWrites'],
        );
    }

    /**
     * The cache has no owner: what only the signed-in player may see would stay on the device after they sign out
     */
    public function testThePictureEditorsPrivatePicturesAreLeftToTheBrowser(): void
    {
        foreach (['picture of the month recap', 'picture of the result picture editor'] as $scenario) {
            $result = self::answerTo($scenario);
            self::assertSame([false, [], []], [$result['intercepted'], $result['cacheReads'], $result['cacheWrites']], $scenario);
        }

        self::assertSame([self::MONTH_PICTURE, self::RESULT_PICTURE], self::answerTo('activation')['activation']['dropped'] ?? null, 'those stored before go, no other image does');
    }

    /**
     * @return list<array{name: string, expect: string, path: string, mode: string, destination: string, accept: string, offline?: bool, failingFetches?: int, onLine?: bool, aborted?: bool, preload?: string, activate?: string, stored?: list<string>, cachedContentType?: string, networkContentType?: string, networkCacheControl?: string}>
     */
    private static function scenarios(): array
    {
        return [
            ['name' => 'Chrome navigation / reload / PWA launch', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT],
            ['name' => 'Firefox navigation advertising image types', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::FIREFOX_LEGACY_NAVIGATION_ACCEPT],
            ['name' => 'Safari navigation', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::SAFARI_NAVIGATION_ACCEPT],
            ['name' => 'Turbo Drive visit', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'same-origin', 'destination' => '', 'accept' => self::TURBO_VISIT_ACCEPT],
            ['name' => 'Turbo Frame load', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'cors', 'destination' => '', 'accept' => self::TURBO_VISIT_ACCEPT],
            ['name' => 'fetch() asking for HTML', 'expect' => 'fresh-document', 'path' => '/en/first-try-check', 'mode' => 'cors', 'destination' => '', 'accept' => 'text/html'],
            ['name' => "a collection's list as data", 'expect' => 'fresh-document', 'path' => '/en/collection-list/018d0008-0000-0000-0000-000000000001/data.json', 'mode' => 'cors', 'destination' => '', 'accept' => 'application/json', 'networkContentType' => 'application/json'],
            ['name' => "a collection's rows", 'expect' => 'fresh-document', 'path' => '/en/main-collection-list/018d0000-0000-0000-0000-000000000005/rows?ids=018d0003-0000-0000-0000-000000000001', 'mode' => 'cors', 'destination' => '', 'accept' => '*/*'],
            ['name' => 'the solved puzzles as data', 'expect' => 'fresh-document', 'path' => '/en/solved-puzzles-list/018d0000-0000-0000-0000-000000000005/data.json', 'mode' => 'cors', 'destination' => '', 'accept' => 'application/json', 'networkContentType' => 'application/json'],
            ['name' => 'the unsolved puzzles as data', 'expect' => 'fresh-document', 'path' => '/en/unsolved-puzzles-list/018d0000-0000-0000-0000-000000000005/data.json', 'mode' => 'cors', 'destination' => '', 'accept' => 'application/json', 'networkContentType' => 'application/json'],
            ['name' => 'rows of the unsolved puzzles', 'expect' => 'fresh-document', 'path' => '/en/unsolved-puzzles-list/018d0000-0000-0000-0000-000000000005/rows?ids=018d0003-0000-0000-0000-000000000001', 'mode' => 'cors', 'destination' => '', 'accept' => '*/*'],
            ['name' => 'the wishlist as data', 'expect' => 'fresh-document', 'path' => '/en/wishlist-list/018d0000-0000-0000-0000-000000000005/data.json', 'mode' => 'cors', 'destination' => '', 'accept' => 'application/json', 'networkContentType' => 'application/json'],
            ['name' => 'rows of the wishlist', 'expect' => 'fresh-document', 'path' => '/en/wishlist-list/018d0000-0000-0000-0000-000000000005/rows?ids=018d0003-0000-0000-0000-000000000001', 'mode' => 'cors', 'destination' => '', 'accept' => '*/*'],
            ['name' => 'rows of the solved puzzles', 'expect' => 'fresh-document', 'path' => '/en/solved-puzzles-list/018d0000-0000-0000-0000-000000000005/rows?ids=018d0003-0000-0000-0000-000000000001', 'mode' => 'cors', 'destination' => '', 'accept' => '*/*'],
            ['name' => "somebody's solved puzzles on paper", 'expect' => 'fresh-document', 'path' => '/en/solved-puzzles-print/018d0000-0000-0000-0000-000000000005', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT],
            ['name' => "somebody's wishlist on paper", 'expect' => 'fresh-document', 'path' => '/en/wish-list-print/018d0000-0000-0000-0000-000000000005', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT],
            ['name' => "the marketplace's next offers", 'expect' => 'fresh-document', 'path' => '/en/marketplace-offers?offset=21', 'mode' => 'cors', 'destination' => '', 'accept' => 'application/json', 'networkContentType' => 'application/json'],
            ['name' => "the next rows of a player's results", 'expect' => 'fresh-document', 'path' => '/en/player-result-rows/018d0000-0000-0000-0000-000000000005?offset=50', 'mode' => 'cors', 'destination' => '', 'accept' => 'application/json', 'networkContentType' => 'application/json'],
            ['name' => "the next rows of one puzzle's times", 'expect' => 'fresh-document', 'path' => '/en/puzzle/018d0003-0000-0000-0000-000000000001/times-rows/solo?step=more', 'mode' => 'cors', 'destination' => '', 'accept' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml', 'networkContentType' => 'text/vnd.turbo-stream.html'],
            ['name' => 'Turbo Drive visit while offline', 'expect' => 'not-intercepted', 'path' => '/en/hub', 'mode' => 'cors', 'destination' => '', 'accept' => self::TURBO_VISIT_ACCEPT, 'offline' => true],
            ['name' => 'navigation to a URL that looks like an image', 'expect' => 'fresh-document', 'path' => '/en/result-image/abc.png', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT],
            ['name' => 'navigation with an image-only Accept header', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_IMAGE_ACCEPT],
            ['name' => 'iframe document', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'iframe', 'accept' => self::CHROME_NAVIGATION_ACCEPT],
            ['name' => 'live entry navigation (round)', 'expect' => 'fresh-document', 'path' => '/en/live-results/018d0020-0000-0000-0000-000000000101', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT],
            ['name' => 'live entry navigation (printed table tag)', 'expect' => 'fresh-document', 'path' => '/live/018d0020-0000-0000-0000-000000000c01/t/12', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::SAFARI_NAVIGATION_ACCEPT],
            ['name' => 'live entry navigation offline', 'expect' => 'offline-copy', 'path' => '/en/live-results/018d0020-0000-0000-0000-000000000101', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'offline' => true],
            ['name' => 'image', 'expect' => 'cached', 'path' => '/img/speedpuzzling-logo.png', 'mode' => 'no-cors', 'destination' => 'image', 'accept' => self::CHROME_IMAGE_ACCEPT, 'cachedContentType' => 'image/png', 'networkContentType' => 'image/png'],
            ['name' => 'offline navigation', 'expect' => 'offline', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'offline' => true],
            ['name' => 'navigation failing once', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::SAFARI_NAVIGATION_ACCEPT, 'failingFetches' => 1],
            ['name' => 'navigation with a token in the query failing once', 'expect' => 'fresh-document', 'path' => '/en/login-link/check?user=a&hash=secret', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::SAFARI_NAVIGATION_ACCEPT, 'failingFetches' => 1],
            ['name' => 'navigation while the device knows it is offline', 'expect' => 'offline', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::SAFARI_NAVIGATION_ACCEPT, 'offline' => true, 'onLine' => false],
            ['name' => 'navigation with a preloaded answer', 'expect' => 'preloaded', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'preload' => 'page'],
            ['name' => 'live entry navigation with a preloaded answer', 'expect' => 'preloaded', 'path' => '/en/live-results/018d0020-0000-0000-0000-000000000101', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'preload' => 'page'],
            ['name' => 'navigation preloaded as a redirect', 'expect' => 'preloaded', 'path' => '/en/my-profile', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'preload' => 'redirect'],
            ['name' => 'navigation whose preload was not sent', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'preload' => 'none'],
            ['name' => 'navigation whose preload failed', 'expect' => 'fresh-document', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::SAFARI_NAVIGATION_ACCEPT, 'preload' => 'rejects'],
            ['name' => 'offline navigation whose preload failed', 'expect' => 'offline', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::SAFARI_NAVIGATION_ACCEPT, 'preload' => 'rejects', 'offline' => true],
            ['name' => 'offline live entry navigation whose preload failed', 'expect' => 'offline-copy', 'path' => '/en/live-results/018d0020-0000-0000-0000-000000000101', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'preload' => 'rejects', 'offline' => true],
            ['name' => 'activation', 'expect' => 'activation', 'path' => '/', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'activate' => 'supported', 'stored' => [self::MONTH_PICTURE, '/img/logo.png', self::RESULT_PICTURE]],
            ['name' => 'activation where navigation preload is refused', 'expect' => 'activation', 'path' => '/', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'activate' => 'refused'],
            ['name' => 'activation without navigation preload', 'expect' => 'activation', 'path' => '/', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'activate' => 'missing'],
            ['name' => 'abandoned navigation', 'expect' => 'offline', 'path' => '/en/hub', 'mode' => 'navigate', 'destination' => 'document', 'accept' => self::CHROME_NAVIGATION_ACCEPT, 'offline' => true, 'aborted' => true],
            ['name' => 'image answered no-store', 'expect' => 'cached', 'path' => '/result-image/abc', 'mode' => 'no-cors', 'destination' => 'image', 'accept' => self::CHROME_IMAGE_ACCEPT, 'cachedContentType' => 'image/png', 'networkContentType' => 'image/png', 'networkCacheControl' => 'max-age=0, must-revalidate, no-store, private'],
            ['name' => 'image answered private, max-age', 'expect' => 'cached', 'path' => '/result-image/abc', 'mode' => 'no-cors', 'destination' => 'image', 'accept' => self::CHROME_IMAGE_ACCEPT, 'cachedContentType' => 'image/png', 'networkContentType' => 'image/png', 'networkCacheControl' => 'max-age=3600, private'],
            ['name' => 'picture of the month recap', 'expect' => 'not-intercepted', 'path' => self::MONTH_PICTURE, 'mode' => 'no-cors', 'destination' => 'image', 'accept' => self::CHROME_IMAGE_ACCEPT],
            ['name' => 'picture of the result picture editor', 'expect' => 'not-intercepted', 'path' => self::RESULT_PICTURE, 'mode' => 'no-cors', 'destination' => 'image', 'accept' => self::CHROME_IMAGE_ACCEPT],
            ['name' => 'image answered with html', 'expect' => 'not-stored', 'path' => '/img/missing.png', 'mode' => 'no-cors', 'destination' => 'image', 'accept' => self::CHROME_IMAGE_ACCEPT, 'cachedContentType' => 'image/png'],
            ['name' => 'finish detector bundle, import()', 'expect' => 'not-intercepted', 'path' => self::FINISH_DETECTOR . '/vision_bundle.mjs', 'mode' => 'cors', 'destination' => 'script', 'accept' => '*/*'],
            ['name' => 'finish detector WASM loader, importScripts()', 'expect' => 'not-intercepted', 'path' => self::FINISH_DETECTOR . '/wasm/vision_wasm_internal.js', 'mode' => 'no-cors', 'destination' => 'script', 'accept' => '*/*'],
            ['name' => 'finish detector WASM, fetch()', 'expect' => 'not-intercepted', 'path' => self::FINISH_DETECTOR . '/wasm/vision_wasm_internal.wasm', 'mode' => 'cors', 'destination' => '', 'accept' => '*/*'],
            ['name' => 'finish detector model, fetch()', 'expect' => 'not-intercepted', 'path' => self::FINISH_DETECTOR . '/pose_landmarker_lite.task', 'mode' => 'cors', 'destination' => '', 'accept' => '*/*'],
        ];
    }

    /**
     * @return array{name: string, intercepted: bool, status: null|int, body: null|string, cacheReads: list<string>, cacheWrites: list<string>, networkFetches: list<string>, reports: list<array{url: string, credentials: string, body: array<string, mixed>}>, delays: list<int>, activation: null|array{preloadEnabled: int, claimed: bool, dropped: list<string>}}
     */
    private static function answerTo(string $scenario): array
    {
        if (self::$results === null) {
            $node = new ExecutableFinder()->find('node');

            self::assertIsString($node, 'node is required to execute the service worker - it is part of the base image');

            $process = new Process([$node, __DIR__ . '/service-worker-harness.js']);
            $process->setInput((string) json_encode(self::scenarios()));
            $process->mustRun();

            /** @var list<array{name: string, intercepted: bool, status: null|int, body: null|string, cacheReads: list<string>, cacheWrites: list<string>, networkFetches: list<string>, reports: list<array{url: string, credentials: string, body: array<string, mixed>}>, delays: list<int>, activation: null|array{preloadEnabled: int, claimed: bool, dropped: list<string>}}> $decoded */
            $decoded = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

            self::$results = array_column($decoded, null, 'name');
        }

        self::assertArrayHasKey($scenario, self::$results);

        return self::$results[$scenario];
    }
}
