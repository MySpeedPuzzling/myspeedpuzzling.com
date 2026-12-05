<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Every entry's best time on a Times board (GetFastestPlayers / GetFastestPairs / GetFastestGroups) - the costly part
 * of each board statement: one aggregate over every time of the piece count (production 2026-12-05: ~85 of the
 * ~100 ms of a 500-piece board; 7,300 players out of 394k solo times). It is the same for everybody, so it is kept for
 * TTL_SECONDS per board (type + piece count) and handed back to the statement as arrays: entry, best seconds and the
 * id of that best time. Ranking, the viewer's row and the details still run in SQL
 * (TimesLeaderboardSql::bestTimesFromSnapshot()), and every read checks the snapshot against the database:
 *  - who stands on the board (private players, the members rule of pairs and teams, the country) is decided now;
 *  - a stored best that was deleted, edited, marked for verification or moved to another player or team makes its
 *    entry fresh (one primary key lookup per entry);
 *  - fresh entries are read live: those with a time saved since the snapshot (`tracked_at` after the build, minus
 *    FRESH_MARGIN_SECONDS so a save committing while the snapshot is read is not missed) and the viewer's own.
 * What waits for the next build (at most TTL_SECONDS), unless it is the viewer's: a time saved with an older
 * `tracked_at` - an imported event result (tracked when solved), a spreadsheet import, a claim of an imported result;
 * another time of an entry edited to faster than its stored best or cleared of its verification mark; a stored best
 * moved to a puzzle of another piece count (still counted here, its row left out).
 * A viewer who hides somebody gets a board without them, which is not the shared one: read live, as before.
 *
 * Shared by the board and its actions: the overview's tables, the full boards in every country, "Show more" and the gap
 * row read one snapshot instead of rebuilding the board on every tap (2026-12, production: "Show more" p50 1.8 s).
 */
final readonly class TimesBoardSnapshot
{
    public const int TTL_SECONDS = 600;
    public const int FRESH_MARGIN_SECONDS = 60;

    /**
     * The aggregate the snapshot is built from, as `best`: the fastest time of the group as 9 digits of seconds followed
     * by its id (the smallest id among equal times) - one aggregate gives both
     */
    public const string BEST_SQL = "MIN((lpad(pst.seconds_to_solve::text, 9, '0') || pst.id::text) COLLATE \"C\") AS best";

    public function __construct(
        private CacheInterface $timesBoardSnapshotCache,
        private ClockInterface $clock,
        private bool $enabled = true,
    ) {
    }

    /**
     * The board's best times as Postgres array literals (`entries` uuid[], `seconds` int[], `times` uuid[], in the same
     * order) and `since` - times saved after it are read live. `built` says this call has just read them from the
     * database: they are current, nothing to check (TimesLeaderboardSql::bestTimesFromNewSnapshot()). Null when the
     * board must be read live (somebody hidden, or switched off).
     *
     * @param callable(): list<array<string, mixed>> $fetch rows with `entry_id` and `best` (BEST_SQL)
     * @return null|array{entries: string, seconds: string, times: string, since: string, built: bool}
     */
    public function bestTimes(bool $shareable, string $key, callable $fetch): null|array
    {
        if ($shareable === false || $this->enabled === false) {
            return null;
        }

        $built = false;

        /** @var array{entries: string, seconds: string, times: string, since: string} $snapshot */
        $snapshot = $this->timesBoardSnapshotCache->get('times_board_snapshot_v2_' . md5($key), function (ItemInterface $item) use ($fetch, &$built): array {
            $item->expiresAfter(self::TTL_SECONDS);
            $since = $this->clock->now()->modify('-' . self::FRESH_MARGIN_SECONDS . ' seconds')->format('Y-m-d H:i:s');
            $built = true;

            return self::arrays($fetch()) + ['since' => $since];
        });

        return $snapshot + ['built' => $built];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{entries: string, seconds: string, times: string}
     */
    public static function arrays(array $rows): array
    {
        $entries = [];
        $seconds = [];
        $times = [];

        foreach ($rows as $row) {
            $entry = $row['entry_id'] ?? null;
            $best = $row['best'] ?? null;

            // Ids and whole seconds from our own statement - checked anyway, they become array literals
            if (
                !is_string($entry)
                || preg_match('/^[0-9a-f-]{36}$/i', $entry) !== 1
                || !is_string($best)
                || preg_match('/^(\d{9})([0-9a-f-]{36})$/i', $best, $parts) !== 1
            ) {
                continue;
            }

            $entries[] = $entry;
            $seconds[] = (int) $parts[1];
            $times[] = $parts[2];
        }

        return [
            'entries' => '{' . implode(',', $entries) . '}',
            'seconds' => '{' . implode(',', $seconds) . '}',
            'times' => '{' . implode(',', $times) . '}',
        ];
    }
}
