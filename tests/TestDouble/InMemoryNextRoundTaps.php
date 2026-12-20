<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use RuntimeException;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;

/**
 * NextRoundTaps without Redis - the test environment's (config/services_test.php). STATIC on purpose: the tap and the next
 * state are two requests, and the WebTestCase browser reboots the kernel between them. A moment only counts for rounds that
 * ended before it, so a test that needs none left behind calls reset() in setUp().
 */
final class InMemoryNextRoundTaps implements NextRoundTaps
{
    /** @var array<string, int> by person, and by round ("round:…") */
    private static array $moments = [];

    /** @var array<string, array<string, array{roundId: string, seenMs: int}>> by next round, by participant */
    private static array $stays = [];

    /** redis-state is gone: writes throw, reads answer as the real one does */
    public static bool $broken = false;

    public function record(string $participantId, string $nextRoundId, int $atMs): void
    {
        self::failWhenBroken();
        self::$moments[strtolower($participantId)] = $atMs;
        unset(self::$stays[strtolower($nextRoundId)][strtolower($participantId)]);
    }

    public function recordForEverybody(string $nextRoundId, int $atMs, bool $onlyIfKnown = false): void
    {
        self::failWhenBroken();
        $key = 'round:' . strtolower($nextRoundId);

        if ($onlyIfKnown === false || isset(self::$moments[$key])) {
            self::$moments[$key] = max($atMs, self::$moments[$key] ?? 0);
        }
    }

    public function lastOf(string $participantId, string $nextRoundId): null|int
    {
        $moments = self::$broken ? [] : array_filter([
            self::$moments[strtolower($participantId)] ?? null,
            self::$moments['round:' . strtolower($nextRoundId)] ?? null,
        ], is_int(...));

        return $moments === [] ? null : max($moments);
    }

    public function calledAt(string $nextRoundId): null|int
    {
        return self::$broken ? null : self::$moments['round:' . strtolower($nextRoundId)] ?? null;
    }

    public function stays(string $participantId, string $nextRoundId, string $roundId, int $nowMs): void
    {
        self::failWhenBroken();
        self::$stays[strtolower($nextRoundId)][strtolower($participantId)] = ['roundId' => strtolower($roundId), 'seenMs' => $nowMs];
    }

    public function staying(string $nextRoundId, int $nowMs): array
    {
        self::failWhenBroken();
        $sinceMs = max($nowMs - OnlinePresence::GONE_AFTER_MS, self::$moments['round:' . strtolower($nextRoundId)] ?? 0);

        return array_filter(self::$stays[strtolower($nextRoundId)] ?? [], static fn (array $page): bool => $page['seenMs'] > $sinceMs);
    }

    public static function reset(): void
    {
        self::$moments = self::$stays = [];
        self::$broken = false;
    }

    private static function failWhenBroken(): void
    {
        if (self::$broken) {
            throw new RuntimeException('redis-state is gone');
        }
    }
}
