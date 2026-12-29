<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * How many watch the Stage of a day now (docs/features/online-competitions/venue-parts.md §3 "As built: A - Stage") -
 * "Everyone watching sees and hears you · 23 watching", and the hosts' counts line. Two parts:
 *
 * - **the hall**: every read of `/api/compete/{token}/stage` that is not refused, and every read of somebody still solving
 *   who hears the hosts, puts the link's participant into one hash per event day (seen()); counted = seen within
 *   SEEN_FOR_MS - the pages read every 20-30 s, so one page is one person here, whatever its devices;
 * - **spectators** of the public stage meeting (PR S): added by S beside count(), this counts the hall only.
 *
 * Telemetry, never Postgres: kept in the online rounds' presence (OnlinePresence - redis-state in production), one
 * atomic write per read that also renews the hash's expiry. Nothing here may fail a read: an error is a count of
 * nobody (logged at info).
 */
final readonly class StageAudience
{
    public const int SEEN_FOR_MS = 45_000;
    private const string KEY_PREFIX = 'stage-audience:';

    public function __construct(
        private OnlinePresence $presence,
        private LoggerInterface $logger,
    ) {
    }

    public function seen(LoungeDay $day, string $participantId, int $nowMs): void
    {
        try {
            $this->presence->beat(self::key($day), strtolower($participantId), [], $nowMs);
        } catch (\Throwable $exception) {
            $this->logger->info('A stage watcher could not be counted', ['exception' => $exception]);
        }
    }

    /**
     * @param null|string $besides a participant left out of the count - the guest's own page: "N watching" are the others
     */
    public function count(LoungeDay $day, int $nowMs, null|string $besides = null): int
    {
        try {
            $seen = $this->presence->forRound(self::key($day));
        } catch (\Throwable $exception) {
            $this->logger->info('The stage\'s watchers could not be read', ['exception' => $exception]);

            return 0;
        }

        if ($besides !== null) {
            unset($seen[strtolower($besides)]);
        }

        return count(array_filter(
            $seen,
            static fn (array $beat): bool => is_int($beat['lastSeenMs'] ?? null) && $nowMs - $beat['lastSeenMs'] <= self::SEEN_FOR_MS,
        ));
    }

    private static function key(LoungeDay $day): string
    {
        return self::KEY_PREFIX . strtolower($day->competitionId) . ':' . StageDays::dateOf($day)->format('Y-m-d');
    }
}
