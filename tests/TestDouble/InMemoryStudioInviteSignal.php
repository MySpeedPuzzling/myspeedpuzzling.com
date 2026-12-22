<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use SpeedPuzzling\Web\Services\LiveVideo\StudioInviteSignal;

/**
 * StudioInviteSignal without Redis - the test environment's (config/services_test.php; the functional tests run no
 * Redis). STATIC on purpose: the organiser's invitation and the participant's next heartbeat are two requests, and the
 * WebTestCase browser reboots the kernel between them. Call reset() in setUp().
 */
final class InMemoryStudioInviteSignal implements StudioInviteSignal
{
    /** @var array<string, array{inviteId: string, expiresAt: int}> */
    private static array $signals = [];

    /** Redis is down: clear() throws (what comes after an invitation's end must not depend on it) */
    public static bool $broken = false;

    public function raise(string $roundId, string $participantId, string $inviteId, int $ttlSeconds): void
    {
        self::$signals[self::key($roundId, $participantId)] = [
            'inviteId' => strtolower($inviteId),
            // Real time on purpose: it stands in for a Redis TTL, which Redis counts on its own clock
            // @phpstan-ignore clock.systemTime (stands in for a Redis TTL, which Redis counts on its own clock)
            'expiresAt' => time() + max(1, $ttlSeconds),
        ];
    }

    public function open(string $roundId, string $participantId): null|string
    {
        $signal = self::$signals[self::key($roundId, $participantId)] ?? null;

        // @phpstan-ignore clock.systemTime (stands in for a Redis TTL, which Redis counts on its own clock)
        return $signal === null || $signal['expiresAt'] <= time() ? null : $signal['inviteId'];
    }

    public function clear(string $roundId, string $participantId, string $inviteId): void
    {
        if (self::$broken) {
            throw new \RuntimeException('Redis is not reachable (test double)');
        }

        $key = self::key($roundId, $participantId);

        if ((self::$signals[$key]['inviteId'] ?? null) === strtolower($inviteId)) {
            unset(self::$signals[$key]);
        }
    }

    public static function reset(): void
    {
        self::$signals = [];
        self::$broken = false;
    }

    private static function key(string $roundId, string $participantId): string
    {
        return strtolower($roundId) . ':' . strtolower($participantId);
    }
}
