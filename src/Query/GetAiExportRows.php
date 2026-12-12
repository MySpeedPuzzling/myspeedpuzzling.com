<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Generator;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\AiExport;

/**
 * The records of the AI exports (docs/features/internal-api.md "AI exports"), already shaped for NDJSON: camelCase
 * keys, ids as UUID strings, timestamps ISO-8601 UTC (`…Z` - the database keeps UTC without a zone).
 *
 * Read in keyset chunks of CHUNK_SIZE rows, so a whole export never sits in memory (pdo_pgsql buffers every result
 * set whole). One "now" for every chunk of a run, so a secret puzzle is either in or out for the whole export.
 *
 * What never leaves through here (D3 of the ai repository, .claude/rules/queries.md): e-mails, names (players', guests',
 * the free-text lending names), free text (comments, notes), custom field values, photos or storage paths; secret
 * puzzles (hide_until / hide_image_until ahead); suspicious and unfinished results; guests - only registered players'
 * ids. A deleted account's rows are gone or turned into guests by DeletePlayerHandler, so it never appears.
 * Private players and blocklists are not applied (no viewer; results stay where MSP shows them) - an open decision in
 * the doc.
 *
 * The one deliberate exception to "no free text": the `searches` export carries the text typed into the site and puzzle
 * search (search_query_log, decision D10 of the ai repository) - typed into a search box, never tied to any player (the
 * log stores no player, session, IP or user agent; docs/features/search-query-log.md).
 */
readonly final class GetAiExportRows
{
    public const int CHUNK_SIZE = 5000;

    private const string NIL_UUID = '00000000-0000-0000-0000-000000000000';

    private const string ISO_UTC = 'YYYY-MM-DD"T"HH24:MI:SS"Z"';

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(AiExport $export, int $chunkSize = self::CHUNK_SIZE): Generator
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $chunkSize = max(1, $chunkSize);

        return match ($export) {
            AiExport::Solves => $this->solves($now, $chunkSize),
            // A player's items come whole in one chunk - a tenth as many players as rows
            AiExport::Shelf => $this->shelf($now, max(1, intdiv($chunkSize, 10))),
            AiExport::Wishes => $this->wishes($now, $chunkSize),
            AiExport::Lends => $this->lends($now, $chunkSize),
            AiExport::Searches => $this->searches($chunkSize),
        };
    }

    /**
     * One record per registered player of a timed or untimed solve (a relay team's result of one puzzle has no time of
     * its own - IsRelayResult - and reads like an untimed team solve): the tracking player of a solo result, every
     * registered member of a pair/team (guests left out), so (id, playerId) is unique and a group result appears
     * once per member. Suspicious and unfinished (pieces placed) results are left out entirely.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function solves(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $countsAsSolve = CountsAsSolve::condition('pst');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
WITH chunk AS (
    SELECT
        pst.id,
        pst.puzzle_id,
        pst.player_id,
        pst.puzzling_team_id,
        pst.puzzling_type,
        pst.seconds_to_solve,
        pst.first_attempt,
        pst.unboxed,
        COALESCE(pst.finished_at, pst.tracked_at) AS solved_at,
        CASE WHEN pst.finished_at IS NOT NULL THEN pst.finished_at_precision END AS solved_at_precision
    FROM puzzle_solving_time pst
    JOIN puzzle p ON p.id = pst.puzzle_id
    WHERE pst.id > :after
        AND pst.suspicious = false
        AND {$countsAsSolve}
        AND {$hidden}
    ORDER BY pst.id
    LIMIT :limit
)
SELECT
    chunk.id::text AS id,
    chunk.puzzle_id::text AS puzzle_id,
    member.player_id::text AS player_id,
    to_char(chunk.solved_at, '{$iso}') AS solved_at,
    chunk.solved_at_precision,
    chunk.seconds_to_solve,
    chunk.first_attempt,
    chunk.unboxed,
    chunk.puzzling_type
FROM chunk
LEFT JOIN LATERAL (
    SELECT chunk.player_id AS player_id WHERE chunk.puzzling_team_id IS NULL
    UNION ALL
    SELECT ptm.player_id FROM puzzling_team_member ptm WHERE ptm.team_id = chunk.puzzling_team_id
) member ON true
ORDER BY chunk.id, member.player_id
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            $timesInChunk = [];

            foreach ($rows as $row) {
                /** @var array{id: string, puzzle_id: string, player_id: null|string, solved_at: string, solved_at_precision: null|string, seconds_to_solve: null|int, first_attempt: bool, unboxed: bool, puzzling_type: string} $row */
                $timesInChunk[$row['id']] = true;
                $after = $row['id'];

                // A tracker-less imported result or a guest member: no registered player, no record
                if ($row['player_id'] === null) {
                    continue;
                }

                yield [
                    'id' => $row['id'],
                    'puzzleId' => $row['puzzle_id'],
                    'playerId' => $row['player_id'],
                    'solvedAt' => $row['solved_at'],
                    // null = the moment is known; day / month / year = an imported or typed date known only to
                    // that, standing on its first moment (DatePrecision)
                    'solvedAtPrecision' => $row['solved_at_precision'],
                    'seconds' => $row['seconds_to_solve'],
                    'firstAttempt' => $row['first_attempt'],
                    'unboxed' => $row['unboxed'],
                    'kind' => match ($row['puzzling_type']) {
                        'duo' => 'pair',
                        'team' => 'team',
                        default => 'solo',
                    },
                ];
            }
        } while (count($timesInChunk) === $chunkSize);
    }

    /**
     * What a player owns: one record per player and puzzle, whatever collections it sits in (addedAt = the earliest).
     * Whether they solved it is left to the consumer (the solves export) - one rule for "solved", not two.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function shelf(string $now, int $playersPerChunk): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $afterPlayer = self::NIL_UUID;

        // Chunked by players (player's primary key), not by (player, puzzle): a row-value keyset over the grouped
        // items would re-read and re-sort every remaining item for each chunk
        do {
            /** @var list<string> $playerIds */
            $playerIds = $this->database->executeQuery(
                'SELECT id::text FROM player WHERE id > :after ORDER BY id LIMIT :limit',
                ['after' => $afterPlayer, 'limit' => $playersPerChunk],
            )->fetchFirstColumn();

            if ($playerIds === []) {
                break;
            }

            $afterPlayer = $playerIds[array_key_last($playerIds)];

            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    ci.player_id::text AS player_id,
    ci.puzzle_id::text AS puzzle_id,
    to_char(MIN(ci.added_at), '{$iso}') AS added_at
FROM collection_item ci
JOIN puzzle p ON p.id = ci.puzzle_id
WHERE ci.player_id IN (:players)
    AND {$hidden}
GROUP BY ci.player_id, ci.puzzle_id
ORDER BY ci.player_id, ci.puzzle_id
SQL,
                ['players' => $playerIds, 'now' => $now],
                ['players' => ArrayParameterType::STRING],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{player_id: string, puzzle_id: string, added_at: string} $row */
                yield [
                    'playerId' => $row['player_id'],
                    'puzzleId' => $row['puzzle_id'],
                    'addedAt' => $row['added_at'],
                ];
            }
        } while (count($playerIds) === $playersPerChunk);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function wishes(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    w.id::text AS id,
    w.player_id::text AS player_id,
    w.puzzle_id::text AS puzzle_id,
    to_char(w.added_at, '{$iso}') AS added_at
FROM wish_list_item w
JOIN puzzle p ON p.id = w.puzzle_id
WHERE w.id > :after
    AND {$hidden}
ORDER BY w.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, player_id: string, puzzle_id: string, added_at: string} $row */
                $after = $row['id'];

                yield [
                    'playerId' => $row['player_id'],
                    'puzzleId' => $row['puzzle_id'],
                    'addedAt' => $row['added_at'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * Every hand-over of a lent puzzle (lent_puzzle_transfer, kept after the lending ended): a side that is not a
     * registered player (a name typed by hand) is null - the name never leaves; a hand-over with neither side a player,
     * or without a known puzzle, is left out. `type` = initial_lend | pass | return.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function lends(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    t.id::text AS id,
    p.id::text AS puzzle_id,
    t.from_player_id::text AS from_player_id,
    t.to_player_id::text AS to_player_id,
    to_char(t.transferred_at, '{$iso}') AS transferred_at,
    t.transfer_type
FROM lent_puzzle_transfer t
LEFT JOIN lent_puzzle lp ON lp.id = t.lent_puzzle_id
JOIN puzzle p ON p.id = COALESCE(t.puzzle_id, lp.puzzle_id)
WHERE t.id > :after
    AND (t.from_player_id IS NOT NULL OR t.to_player_id IS NOT NULL)
    AND {$hidden}
ORDER BY t.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, puzzle_id: string, from_player_id: null|string, to_player_id: null|string, transferred_at: string, transfer_type: string} $row */
                $after = $row['id'];

                yield [
                    'id' => $row['id'],
                    'puzzleId' => $row['puzzle_id'],
                    'fromPlayerId' => $row['from_player_id'],
                    'toPlayerId' => $row['to_player_id'],
                    'at' => $row['transferred_at'],
                    'type' => $row['transfer_type'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * Every logged search of the last 90 days (search_query_log, pruned daily), oldest first - the uuid7 id is the
     * keyset cursor and stays inside: a record says what was searched, never who or which row.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function searches(int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    s.id::text AS id,
    to_char(s.searched_at, '{$iso}') AS searched_at,
    s.query,
    s.locale,
    s.surface,
    s.result_count,
    s.signed_in,
    s.platform
FROM search_query_log s
WHERE s.id > :after
ORDER BY s.id
LIMIT :limit
SQL,
                ['after' => $after, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, searched_at: string, query: string, locale: string, surface: string, result_count: null|int, signed_in: bool, platform: string} $row */
                $after = $row['id'];

                yield [
                    'at' => $row['searched_at'],
                    'query' => $row['query'],
                    'locale' => $row['locale'],
                    'surface' => $row['surface'],
                    'resultCount' => $row['result_count'],
                    'signedIn' => $row['signed_in'],
                    'platform' => $row['platform'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * Secret puzzles (a reveal date ahead for the puzzle or its picture) never leave: no training row for them.
     */
    private static function secretPuzzleExcluded(string $alias): string
    {
        return "({$alias}.hide_until IS NULL OR {$alias}.hide_until <= :now) AND ({$alias}.hide_image_until IS NULL OR {$alias}.hide_image_until <= :now)";
    }
}
