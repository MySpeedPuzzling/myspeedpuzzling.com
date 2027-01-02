<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Tests\ScriptHarnessProcess;

/**
 * No endless loading in the apps (assets/native_visit_limit.js, docs/features/mobile-apps/native-chrome.md "No endless
 * loading"), on the real Turbo of node_modules with a server that answers late, stops half-way or never answers
 * (tests/native-visit-limit-harness.mjs, virtual clock).
 */
final class NativeVisitLimitScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/../../native-visit-limit-harness.mjs';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    public function testAPageNeverAnsweredFails(): void
    {
        $result = $this->harness(['answerAfter' => null]);

        self::assertCount(1, $result['log'], 'the shell hears of the failure once');
        self::assertSame('failed', $result['log'][0]['event']);
        self::assertSame(-1, $result['log'][0]['statusCode'] ?? null, 'a timeout: "This is taking too long"');
        self::assertEqualsWithDelta(12000, $result['log'][0]['at'], 1500);
        self::assertTrue($result['requests'][0]['aborted'], 'a late answer cannot replace the error screen');
        self::assertSame([['path' => 'https://msp.test/en/puzzle', 'kind' => 'no_answer']], $result['beacons']);
    }

    /**
     * The server is there and the page takes too long: a status above 0 gives the shells' error screen with "Try again" at
     * once; with -1 both ask for the same heavy page again first
     */
    public function testASlowServerIsSaidAtOnce(): void
    {
        $result = $this->harness(['answerAfter' => null, 'health' => 50]);

        self::assertSame([['failed', 599]], array_map(static fn (array $entry): array => [$entry['event'], $entry['statusCode'] ?? null], $result['log']));
        self::assertEqualsWithDelta(12000, $result['log'][0]['at'], 1500);
        self::assertTrue($result['requests'][0]['aborted'], 'a late answer cannot replace the error screen');
        self::assertCount(1, $result['requests'], 'the page is asked for once');
        self::assertSame([['path' => 'https://msp.test/en/puzzle', 'kind' => 'slow_server']], $result['beacons']);
        self::assertCount(1, $result['questions'], 'one question for a visit');
        self::assertSame(['no-store', 'omit'], [$result['questions'][0]['cache'], $result['questions'][0]['credentials']]);
        self::assertNull($result['questions'][0]['abortedAt']);
    }

    /**
     * Nobody, a server that is going away or a page of the edge's own: the shells look for the reason as they always did
     */
    public function testWithoutAClearAnswerNothingChanges(): void
    {
        $cases = [
            'never answered' => ['health' => null],
            'answered too late' => ['health' => 3500],
            'going away' => ['health' => 50, 'healthStatus' => 503, 'healthAnswer' => '{"status":"draining"}'],
            'the edge' => ['health' => 50, 'healthAnswer' => '<html>Are you a person?</html>'],
        ];
        foreach ($cases as $case => $input) {
            $result = $this->harness(['answerAfter' => null] + $input);

            self::assertSame([-1], array_column($result['log'], 'statusCode'), $case);
            self::assertEqualsWithDelta(12000, $result['log'][0]['at'], 1500, $case);
            self::assertSame(['no_answer'], array_column($result['beacons'], 'kind'), $case);
            self::assertCount(1, $result['questions'], $case);
        }
    }

    public function testTheQuestionIsSpreadAndHasAShortLimit(): void
    {
        $asked = [];
        foreach ([0, 0.5, 0.999] as $random) {
            $result = $this->harness(['answerAfter' => null, 'random' => $random]);
            $asked[] = $at = $result['questions'][0]['at'];
            $aborted = $result['questions'][0]['abortedAt'];

            self::assertNotNull($aborted);
            self::assertLessThanOrEqual(3000, $aborted - $at);
        }

        self::assertEqualsWithDelta(8000, $asked[0], 1100);
        self::assertEqualsWithDelta(750, $asked[1] - $asked[0], 20);
        self::assertEqualsWithDelta(1498, $asked[2] - $asked[0], 20);
    }

    public function testAPageThatComesAsksNothing(): void
    {
        foreach ([0, 3800, 7500] as $answerAfter) {
            self::assertSame([], $this->harness(['answerAfter' => $answerAfter, 'health' => 50])['questions'], (string) $answerAfter);
        }
    }

    public function testHeadersEndTheQuestion(): void
    {
        $result = $this->harness(['answerAfter' => 9500, 'health' => null]);

        self::assertSame(['completed'], array_column($result['log'], 'event'));
        self::assertEqualsWithDelta(9500, $result['questions'][0]['abortedAt'], 100);
    }

    /**
     * A weak line: the server said "I am here" at 9 s, the page's headers come at 10 s and its body slowly after them
     */
    public function testASlowBodyAfterTheQuestionStillCounts(): void
    {
        $result = $this->harness(['answerAfter' => 10000, 'bodyAfter' => 25000, 'health' => 50]);

        self::assertCount(1, $result['questions']);
        self::assertSame(['completed'], array_column($result['log'], 'event'));
        self::assertSame('fetched', $result['text']);
        self::assertSame([], $result['beacons']);

        // The body stops for good: a line that broke, not a slow server
        $result = $this->harness(['answerAfter' => 10000, 'bodyAfter' => null, 'health' => 50]);

        self::assertSame([-1], array_column($result['log'], 'statusCode'));
        self::assertEqualsWithDelta(40000, $result['log'][0]['at'], 1500);
    }

    public function testASlowConnectionThatDeliversIsNotCutOff(): void
    {
        foreach (['slow answer' => [11000, 0], 'slow download' => [5000, 25000]] as $case => [$answerAfter, $bodyAfter]) {
            $result = $this->harness(['answerAfter' => $answerAfter, 'bodyAfter' => $bodyAfter]);

            self::assertSame(['completed'], array_column($result['log'], 'event'), $case);
            self::assertSame('fetched', $result['text'], $case);
            self::assertSame([], $result['beacons'], $case);
        }
    }

    public function testAPageThatStopsHalfWayFailsLater(): void
    {
        $result = $this->harness(['answerAfter' => 1000, 'bodyAfter' => null]);

        self::assertSame(['failed'], array_column($result['log'], 'event'));
        self::assertEqualsWithDelta(40000, $result['log'][0]['at'], 1500);
    }

    public function testOnlyTimeOnScreenCounts(): void
    {
        // The app in the background from the 5th second for 20 s: 7 s are left when the player is back
        $result = $this->harness(['answerAfter' => null, 'hidden' => [5000, 25000]]);

        self::assertSame(['failed'], array_column($result['log'], 'event'));
        self::assertEqualsWithDelta(32000, $result['log'][0]['at'], 2500);
    }

    public function testARefreshOfThePageOnScreenNeverTakesItAway(): void
    {
        // It hangs unseen: the page stays, with whatever was typed into it
        $result = $this->harness(['kind' => 'refresh', 'answerAfter' => null]);

        self::assertSame(['/en/faq'], array_column($result['requests'], 'path'));
        self::assertFalse($result['requests'][0]['aborted']);
        self::assertSame([], $result['log']);
        self::assertSame([], $result['beacons']);
        self::assertSame('first', $result['text']);
        self::assertSame([], $result['questions']);
    }

    /**
     * iOS puts its error screen over whatever is there, so a visit that shows a copy fails as it always did
     */
    public function testACopyOnScreenIsNotCoveredSooner(): void
    {
        $result = $this->harness(['kind' => 'preview', 'answerAfter' => null, 'health' => 50]);

        self::assertSame([-1], array_column($result['log'], 'statusCode'));
        self::assertSame('fetched', $result['text'], 'the copy is there');
        self::assertSame([], $result['questions']);
    }

    /**
     * The apps show their own picture of the page until it is there
     */
    public function testBackWithoutACopyIsNotCoveredSooner(): void
    {
        $result = $this->harness(['kind' => 'back-without-a-copy', 'answerAfter' => null, 'health' => 50]);

        self::assertSame([-1], array_column($result['log'], 'statusCode'));
        self::assertSame(['/en/faq'], array_column($result['requests'], 'path'));
        self::assertSame([], $result['questions']);
    }

    public function testBackToAKeptPageAsksForNothing(): void
    {
        $result = $this->harness(['kind' => 'back-to-a-copy', 'answerAfter' => null, 'health' => 50]);

        self::assertSame(['completed'], array_column($result['log'], 'event'));
        self::assertSame('first', $result['text']);
        self::assertSame([[], [], []], [$result['requests'], $result['questions'], $result['beacons']]);
    }

    public function testARefreshKeepsThePageAlsoWhenTheWindowsAddressIsAnotherOne(): void
    {
        $result = $this->harness(['kind' => 'refresh-address-put-back', 'answerAfter' => null]);

        self::assertCount(1, $result['requests']);
        self::assertSame([], $result['log']);
        self::assertSame('first', $result['text']);
    }

    /**
     * The shells open the same page at another address as a new screen: the old page is gone, waiting would never end
     */
    public function testAFilterNeverAnsweredFails(): void
    {
        // A second tap is counted from that tap. A Live Component's filter is in the window's address, Turbo does not know it
        foreach (['filter' => 12000, 'filter-twice' => 17000, 'filter-and-back' => 17000, 'refresh-of-filtered' => 12000] as $kind => $at) {
            $result = $this->harness(['kind' => $kind, 'answerAfter' => null]);

            self::assertSame(['failed'], array_column($result['log'], 'event'), $kind);
            self::assertEqualsWithDelta($at, $result['log'][0]['at'], 1500, $kind);
        }
    }

    public function testAFormIsNeverCutOff(): void
    {
        $result = $this->harness(['kind' => 'form', 'answerAfter' => 30000, 'wait' => 29000]);

        self::assertSame(['form started'], array_column($result['log'], 'event'));
        self::assertSame([['method' => 'POST', 'path' => '/en/save', 'aborted' => false]], $result['requests'], 'sent once, still waiting');
        self::assertSame([], $result['questions']);
    }

    /**
     * Saving takes 30 s, then redirects: the browser follows inside the form's own request, and the page comes along with the
     * visit - no GET after it that could fail
     */
    public function testASlowSaveEndsOnItsPage(): void
    {
        $result = $this->harness(['kind' => 'form-redirected', 'answerAfter' => null, 'saveAfter' => 30000, 'health' => 50]);

        self::assertSame(['form started', 'form finished', 'completed'], array_column($result['log'], 'event'));
        self::assertSame([['method' => 'POST', 'path' => '/en/save', 'aborted' => false]], $result['requests']);
        self::assertSame([[], []], [$result['questions'], $result['beacons']]);
        self::assertSame('fetched', $result['text']);
    }

    /**
     * The app lost the answer's text and asks for the page the form led to: what was sent is saved, and "our server had a
     * problem" would make people send it again. It fails as it always did, and the form is sent once
     */
    public function testThePageAfterAFormIsNotSaidToBeSlow(): void
    {
        $input = ['kind' => 'form-redirected', 'answerAfter' => null, 'saveAfter' => 500, 'health' => 50, 'textLost' => true];
        $result = $this->harness($input);

        self::assertSame([['POST', '/en/save'], ['GET', '/en/saved']], array_map(static fn (array $request): array => [$request['method'], $request['path']], $result['requests']));
        self::assertSame([-1], array_column($result['log'], 'statusCode'));
        self::assertSame([], $result['questions']);

        // A script that saves by itself says so
        $afterASave = $this->harness(['kind' => 'after-a-save', 'answerAfter' => null, 'health' => 50]);
        self::assertSame([[-1], []], [array_column($afterASave['log'], 'statusCode'), $afterASave['questions']]);

        // A page opened later is any page
        self::assertSame([599], array_column($this->harness(['later' => 10500] + $input)['log'], 'statusCode'));
    }

    public function testAFormsAnswerIsShown(): void
    {
        $result = $this->harness(['kind' => 'with-response', 'answerAfter' => null]);

        self::assertSame(['completed'], array_column($result['log'], 'event'));
        self::assertSame([], $result['requests']);
    }

    public function testTheNextPageHasItsOwnTime(): void
    {
        // Another page opened after 8 s: only that one fails, 12 s after it was opened
        $result = $this->harness(['kind' => 'superseded', 'answerAfter' => null]);

        self::assertSame([['failed', '/en/hub']], array_map(static fn (array $entry): array => [$entry['event'], $entry['path'] ?? null], $result['log']));
        self::assertEqualsWithDelta(20000, $result['log'][0]['at'], 1500);
    }

    public function testTwoVisitsAtOnceAreCountedOnce(): void
    {
        $result = $this->harness(['kind' => 'at-once', 'answerAfter' => null]);

        self::assertSame([['failed', '/en/hub']], array_map(static fn (array $entry): array => [$entry['event'], $entry['path'] ?? null], $result['log']));
        self::assertEqualsWithDelta(12000, $result['log'][0]['at'], 1500);
        self::assertCount(1, $result['beacons']);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{log: list<array{event: string, at: int, path?: string, statusCode?: int}>, requests: list<array{method: string, path: string, aborted: bool}>, questions: list<array{at: int, cache: null|string, credentials: null|string, abortedAt: null|int}>, beacons: list<array{path: string, kind: string}>, text: null|string}
     */
    private function harness(array $input): array
    {
        $result = ScriptHarnessProcess::run(self::HARNESS, $input);
        self::assertIsArray($result);

        /** @var array{log: list<array{event: string, at: int, path?: string, statusCode?: int}>, requests: list<array{method: string, path: string, aborted: bool}>, questions: list<array{at: int, cache: null|string, credentials: null|string, abortedAt: null|int}>, beacons: list<array{path: string, kind: string}>, text: null|string} $result */
        return $result;
    }
}
