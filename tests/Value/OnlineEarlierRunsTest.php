<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\OnlineEarlierRuns;

/**
 * The review's "Earlier runs": what an entry's evidence holds from before a Reset (or a countdown called off).
 */
final class OnlineEarlierRunsTest extends TestCase
{
    private const int OLD_START = 1_792_000_000_000;
    private const int START = self::OLD_START + 900_000;

    public function testNothingBeforeTheOnlyRun(): void
    {
        self::assertNull(OnlineEarlierRuns::untilMs([
            self::event('consent.given', self::START - 120_000),
            self::event('device.ready', self::START - 60_000),
            self::event('countdown.seen', self::START - 9_000, ['startedAtMs' => self::START]),
            self::event('start.seen', self::START + 200, ['startedAtMs' => self::START]),
            self::event('finish.button', self::START + 300_000),
        ], self::START));
    }

    public function testTheRunBeforeAResetEndsAtItsLastMoment(): void
    {
        $events = [
            self::event('consent.given', self::OLD_START - 120_000),
            self::event('device.ready', self::OLD_START - 60_000),
            self::event('start.seen', self::OLD_START + 100, ['startedAtMs' => self::OLD_START]),
            self::event('finish.button', self::OLD_START + 200_000),
            self::event('timeup.pieces', self::OLD_START + 400_000, ['pieces' => 12]),
            // Readied again after the Reset - this run's set-up
            self::event('device.ready', self::START - 30_000),
            self::event('start.seen', self::START + 100, ['startedAtMs' => self::START]),
        ];

        self::assertSame(self::OLD_START + 400_000, OnlineEarlierRuns::untilMs($events, self::START));
    }

    public function testAfterAResetWithNothingStartedEveryRunMomentIsEarlier(): void
    {
        self::assertSame(self::OLD_START + 100, OnlineEarlierRuns::untilMs([
            self::event('device.ready', self::OLD_START - 60_000),
            self::event('start.seen', self::OLD_START + 100, ['startedAtMs' => self::OLD_START]),
        ], null));
        self::assertNull(OnlineEarlierRuns::untilMs([self::event('device.ready', self::OLD_START)], null));
    }

    public function testACountdownCalledOffMarksOnlyItselfAndAnOldPhoneIsPlacedByItsMoment(): void
    {
        $ready = self::event('device.ready', self::START - 120_000);
        $calledOff = self::event('countdown.seen', self::START - 60_000, ['startedAtMs' => self::START - 55_000]);
        $countdown = self::event('countdown.seen', self::START - 8_000, ['startedAtMs' => self::START]);
        $events = [$ready, $calledOff, $countdown];

        // No run started before this one: the set-up before the called-off countdown is still this run's
        self::assertNull(OnlineEarlierRuns::untilMs($events, self::START));
        self::assertFalse(OnlineEarlierRuns::isEarlier($ready, self::START, null));
        self::assertTrue(OnlineEarlierRuns::isEarlier($calledOff, self::START, null));
        self::assertFalse(OnlineEarlierRuns::isEarlier($countdown, self::START, null));

        // No startedAtMs sent: a countdown within 10 s of GO is this run's, an older one is not; an old GO is a run
        self::assertFalse(OnlineEarlierRuns::isEarlier(self::event('countdown.seen', self::START - 8_000), self::START, null));
        self::assertTrue(OnlineEarlierRuns::isEarlier(self::event('countdown.seen', self::START - 40_000), self::START, null));
        self::assertSame(self::START - 40_000, OnlineEarlierRuns::untilMs([self::event('start.seen', self::START - 40_000)], self::START));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{type: string, client_ms: int, payload: array<string, mixed>}
     */
    private static function event(string $type, int $clientMs, array $payload = []): array
    {
        return ['type' => $type, 'client_ms' => $clientMs, 'payload' => $payload];
    }
}
