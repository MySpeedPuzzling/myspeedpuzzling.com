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
    }

    public function testARefreshAfterALiveFilterNeverTakesThePageAway(): void
    {
        foreach (['refresh-of-filtered', 'refresh-address-put-back'] as $kind) {
            $result = $this->harness(['kind' => $kind, 'answerAfter' => null]);

            self::assertCount(1, $result['requests'], $kind);
            self::assertSame([], $result['log'], $kind);
            self::assertSame('first', $result['text'], $kind);
        }
    }

    public function testAFilterNeverAnsweredFails(): void
    {
        $result = $this->harness(['kind' => 'filter', 'answerAfter' => null]);

        self::assertSame(['failed'], array_column($result['log'], 'event'));
        self::assertEqualsWithDelta(12000, $result['log'][0]['at'], 1500);

        // Tapped again after 5 s: counted from that tap
        $twice = $this->harness(['kind' => 'filter-twice', 'answerAfter' => null]);
        self::assertSame(['failed'], array_column($twice['log'], 'event'));
        self::assertEqualsWithDelta(17000, $twice['log'][0]['at'], 1500);

        // Its own search field is what the player asked with
        $search = $this->harness(['kind' => 'filter', 'answerAfter' => null, 'typed' => 'cats', 'extra' => '<form method="get"><input type="search" id="typed"></form>']);
        self::assertSame(['failed'], array_column($search['log'], 'event'));
    }

    /**
     * The error screen would lose the player's work: the page stays
     */
    public function testAFilterNeverTakesThePlayersWorkAway(): void
    {
        $pages = [
            'typed text' => ['typed' => 'a long story', 'extra' => '<form method="post"><textarea id="typed"></textarea></form>'],
            'typed outside a form' => ['typed' => 'a long story', 'extra' => '<textarea id="typed"></textarea>'],
            'a field in use' => ['focus' => 'field', 'extra' => '<form method="post"><input type="text" id="field"></form>'],
            'files' => ['extra' => '<input type="file">'],
            'a component at work' => ['extra' => '<div data-live-is-loading></div>'],
        ];
        foreach ($pages as $case => $page) {
            $result = $this->harness(['kind' => 'filter', 'answerAfter' => null, ...$page]);

            self::assertSame([], $result['log'], $case);
            self::assertSame([], $result['beacons'], $case);
            self::assertFalse($result['requests'][0]['aborted'], $case);
        }

        // Android shows the next screen at once, there is no page left to keep
        $android = $this->harness(['kind' => 'filter', 'answerAfter' => null, 'android' => true, ...$pages['typed text']]);
        self::assertSame(['failed'], array_column($android['log'], 'event'));
    }

    public function testAFormIsNeverCutOff(): void
    {
        $result = $this->harness(['kind' => 'form', 'answerAfter' => 30000, 'wait' => 29000]);

        self::assertSame(['form started'], array_column($result['log'], 'event'));
        self::assertSame([['method' => 'POST', 'path' => '/en/save', 'aborted' => false]], $result['requests'], 'sent once, still waiting');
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
     * @return array{log: list<array{event: string, at: int, path?: string, statusCode?: int}>, requests: list<array{method: string, path: string, aborted: bool}>, beacons: list<array{path: string, kind: string}>, text: null|string}
     */
    private function harness(array $input): array
    {
        $result = ScriptHarnessProcess::run(self::HARNESS, $input);
        self::assertIsArray($result);

        /** @var array{log: list<array{event: string, at: int, path?: string, statusCode?: int}>, requests: list<array{method: string, path: string, aborted: bool}>, beacons: list<array{path: string, kind: string}>, text: null|string} $result */
        return $result;
    }
}
