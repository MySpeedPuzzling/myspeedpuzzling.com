<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\LiveCard;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\StopwatchCardFacts;
use SpeedPuzzling\Web\Results\StopwatchCardWords;
use SpeedPuzzling\Web\Services\LiveCard\StopwatchCardComposer;

/**
 * The card of a push is the card of the page: both compose the cases of tests/fixtures/live-card-cases.json
 * (the page's half: tests/live-card-harness.mjs)
 */
final class StopwatchCardComposerTest extends TestCase
{
    public function testTheServerComposesTheCardOfThePage(): void
    {
        /**
         * @var array{stopwatchId: string, path: string, words: array<string, string>, cases: non-empty-list<array{
         *     name: string, laps: int, totalMs: int, lastStartAtMs: null|int, stoppedAtMs: null|int,
         *     facts: array{name: null|string, title: string, shortTitle: string, bestSeconds: null|int}, card: array<string, mixed>,
         * }>} $file
         */
        $file = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/live-card-cases.json'), true, flags: JSON_THROW_ON_ERROR);
        $words = $file['words'];

        foreach ($file['cases'] as $case) {
            $facts = $case['facts'];
            $card = StopwatchCardComposer::compose(
                $file['stopwatchId'],
                $case['laps'],
                $case['totalMs'],
                $case['lastStartAtMs'],
                $case['stoppedAtMs'],
                new StopwatchCardFacts(name: $facts['name'], title: $facts['title'], shortTitle: $facts['shortTitle'], bestSeconds: $facts['bestSeconds'], stoppedAtMs: $case['stoppedAtMs']),
                new StopwatchCardWords(running: $words['running'], stopped: $words['stopped'], stoppedLine: $words['stoppedLine'], best: $words['best'], bestLine: $words['bestLine'], open: $words['open'], continue: $words['continue']),
                $file['path'],
            );

            // Key by key in the same order: the apps of 1.6.0 know no other names
            self::assertSame($case['card'], json_decode(json_encode($card, JSON_THROW_ON_ERROR), true), $case['name']);
        }
    }
}
