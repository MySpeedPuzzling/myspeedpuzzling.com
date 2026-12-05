<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Every entry's best time on a Times board (GetFastestPlayers / GetFastestPairs / GetFastestGroups) - the costly part
 * of each board statement: one aggregate over every time of the piece count (production 2026-12-05: ~85 of the
 * ~100 ms of a 500-piece board; 7,300 players out of 394k solo times). Without the viewer's blocklist the pool is the
 * same for everybody, so it is kept for TTL_SECONDS and handed back to the statement as two arrays; ranking, the
 * viewer's row and the details still run in SQL (TimesLeaderboardSql::bestTimesFromSnapshot()).
 *
 * Fresh where it matters: every entry with a time saved since the snapshot was taken (FRESH_MARGIN_SECONDS before it,
 * so a save committing while the snapshot is read is not missed) and the viewer's own entries are read live and
 * replace theirs - a new time shows at once, for everybody. Only a change of an older time (an edit, a deletion, a
 * verification mark, a member turning private) waits for the next build, at most TTL_SECONDS. A viewer who hides
 * somebody gets a board without them, which is not the shared one: read live, as before.
 *
 * Shared by the board and its actions: the overview's top rows, the full board, "Show more" and the gap row read one
 * snapshot instead of rebuilding the board on every tap (2026-12, production: "Show more" p50 1.8 s).
 */
final readonly class TimesBoardSnapshot
{
    public const int TTL_SECONDS = 600;
    public const int FRESH_MARGIN_SECONDS = 60;

    public function __construct(
        private CacheInterface $timesBoardSnapshotCache,
        private ClockInterface $clock,
        private bool $enabled = true,
    ) {
    }

    /**
     * The board's best times as Postgres array literals (`entries` uuid[], `seconds` int[], in the same order) and
     * `since` - times saved after it are read live. Null when the board must be read live (somebody hidden, or off).
     *
     * @param callable(): list<array<string, mixed>> $fetch rows with `entry_id` and `best_seconds`
     * @return null|array{entries: string, seconds: string, since: string}
     */
    public function bestTimes(bool $shareable, string $key, callable $fetch): null|array
    {
        if ($shareable === false || $this->enabled === false) {
            return null;
        }

        /** @var array{entries: string, seconds: string, since: string} $snapshot */
        $snapshot = $this->timesBoardSnapshotCache->get('times_board_snapshot_' . md5($key), function (ItemInterface $item) use ($fetch): array {
            $item->expiresAfter(self::TTL_SECONDS);
            $since = $this->clock->now()->modify('-' . self::FRESH_MARGIN_SECONDS . ' seconds')->format('Y-m-d H:i:s');

            return self::arrays($fetch()) + ['since' => $since];
        });

        return $snapshot;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{entries: string, seconds: string}
     */
    public static function arrays(array $rows): array
    {
        $entries = [];
        $seconds = [];

        foreach ($rows as $row) {
            $entry = $row['entry_id'] ?? null;
            $best = $row['best_seconds'] ?? null;

            // Ids and whole seconds from our own statement - checked anyway, they become an array literal
            if (!is_string($entry) || preg_match('/^[0-9a-f-]{36}$/i', $entry) !== 1 || !is_numeric($best)) {
                continue;
            }

            $entries[] = $entry;
            $seconds[] = (int) $best;
        }

        return [
            'entries' => '{' . implode(',', $entries) . '}',
            'seconds' => '{' . implode(',', $seconds) . '}',
        ];
    }
}
