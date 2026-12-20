<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;

/**
 * NextRoundTaps without Redis - the test environment's (config/services_test.php). STATIC on purpose: the tap and the next
 * state are two requests, and the WebTestCase browser reboots the kernel between them. A moment only counts for rounds that
 * ended before it, so a test that needs none left behind calls reset() in setUp().
 */
final class InMemoryNextRoundTaps implements NextRoundTaps
{
    /** @var array<string, int> */
    private static array $taps = [];

    public function record(string $participantId, int $atMs): void
    {
        self::$taps[strtolower($participantId)] = $atMs;
    }

    public function lastOf(string $participantId): null|int
    {
        return self::$taps[strtolower($participantId)] ?? null;
    }

    public static function reset(): void
    {
        self::$taps = [];
    }
}
