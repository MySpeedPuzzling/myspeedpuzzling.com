<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HiddenResultRow;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\RoundDay;

/**
 * The "Hidden for now" block of a player's own profile (docs/features/hidden-results.md §6): the hidden results they
 * track, and - read-only - those a registered co-puzzler tracks with them in it. Only the owner's own page asks (one
 * statement, and only when their profile row says there is something - PlayerProfile::$hasHiddenResults).
 *
 * The tracker of a co-puzzler's row follows the read rules: blocked = the row is left out, private (not on the allow
 * list) = no name, a draft event = no event name; a puzzle a competition keeps secret from the viewer = no name, brand
 * or picture.
 */
readonly final class GetHiddenResults
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<HiddenResultRow> soonest first
     */
    public function forPlayer(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('hidden.player_id');
        $trackerPrivate = $this->privateProfileAccess->sqlIsPrivate('tracker');
        $roundZone = RoundTimezone::sqlResolve('round.timezone', 'c.location_country_code', 'cs.location_country_code');
        // A co-puzzler sees the event only when it is public: the tracker may have picked a round of their own draft
        $eventShown = '(hidden.player_id = :playerId OR ' . IsCompetitionPubliclyVisible::SQL_CONDITION . ')';

        // A round whose day is not known yet releases at the last day of its week (RoundDay)
        $roundStart = RoundDay::sqlLatestStart('round');
        $query = <<<SQL
SELECT
    hidden.id,
    hidden.player_id,
    tracker.name AS tracker_name,
    tracker.code AS tracker_code,
    {$trackerPrivate} AS tracker_private,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.pieces_count,
    puzzle.image AS puzzle_image,
    manufacturer.name AS manufacturer_name,
    hidden.kind,
    hidden.payload ->> 'time' AS time,
    (hidden.payload ->> 'pieces_placed')::int AS pieces_placed,
    (hidden.payload ->> 'time_limit_minutes')::int AS time_limit_minutes,
    (hidden.payload ->> 'first_attempt')::boolean AS first_attempt,
    1 + jsonb_array_length(COALESCE(hidden.payload -> 'group_players', '[]'::jsonb)) AS group_size,
    COALESCE({$roundStart}, hidden.release_at) AS release_at,
    hidden.timezone,
    CASE WHEN {$eventShown} THEN round.id END AS round_id,
    CASE WHEN {$eventShown} THEN round.name END AS round_name,
    CASE WHEN {$eventShown} THEN round.generated_name END AS round_generated_name,
    CASE WHEN {$eventShown} THEN c.name END AS competition_name,
    CASE WHEN round.id IS NOT NULL THEN {$roundZone} END AS round_timezone,
    hidden.status,
    hidden.failure,
    EXISTS (
        SELECT 1 FROM hidden_result owner
        WHERE owner.puzzle_id = hidden.puzzle_id AND owner.keeps_puzzle_secret
    ) AS puzzle_kept_by_hidden_result
FROM hidden_result hidden
INNER JOIN player tracker ON tracker.id = hidden.player_id
INNER JOIN puzzle ON puzzle.id = hidden.puzzle_id
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
LEFT JOIN competition_round round ON round.id = hidden.release_round_id
LEFT JOIN competition c ON c.id = round.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE (
        hidden.player_id = :playerId
        OR hidden.member_player_ids @> jsonb_build_array(CAST(:playerId AS text))
    )
    {$notHidden}
ORDER BY (hidden.status = 'needs_attention') DESC, COALESCE({$roundStart}, hidden.release_at), hidden.id
SQL;

        /** @var list<array{id: string, player_id: string, tracker_name: null|string, tracker_code: string, tracker_private: bool, puzzle_id: string, puzzle_name: string, pieces_count: int, puzzle_image: null|string, manufacturer_name: null|string, kind: string, time: null|string, pieces_placed: null|int|string, time_limit_minutes: null|int|string, first_attempt: null|bool, group_size: int|string, release_at: string, timezone: null|string, round_id: null|string, round_name: null|string, round_generated_name: null|string, competition_name: null|string, round_timezone: null|string, status: string, failure: null|string, puzzle_kept_by_hidden_result: bool}> $rows */
        $rows = $this->database->executeQuery($query, ['playerId' => strtolower($playerId)])->fetchAllAssociative();

        if ($rows === []) {
            return [];
        }

        // A puzzle a competition keeps secret (made secret after the row was saved, or an organiser's own test of a
        // round puzzle - docs/features/hidden-results.md §8): named for nobody it is hidden from; whoever sees it is
        // told the row waits for the reveal (one statement more, only for a player with rows)
        $secret = $this->secretPuzzleAccess->secretStateAmongFor(array_column($rows, 'puzzle_id'), $playerId);

        return array_map(static function (array $row) use ($playerId, $secret): HiddenResultRow {
            $hiddenResult = HiddenResultRow::fromDatabaseRow($row, $playerId);
            $puzzleId = strtolower($row['puzzle_id']);

            if (isset($secret['hidden'][$puzzleId])) {
                return $hiddenResult->withSecretPuzzle();
            }

            // A new puzzle kept secret by a waiting hidden result (§18) is not a competition's reveal to wait for: it
            // comes out with its result
            $reveal = $row['puzzle_kept_by_hidden_result'] ? null : ($secret['pendingReveals'][$puzzleId] ?? null);

            return $reveal !== null ? $hiddenResult->withPendingReveal($reveal) : $hiddenResult;
        }, $rows);
    }

    /**
     * "My attempts" on the puzzle page (docs/features/hidden-results.md §17): the same rows as forPlayer(), narrowed to
     * one puzzle - ONE statement over the puzzle_id index, asked only when the viewer's own profile row says there is
     * something waiting (PlayerProfile::$hasHiddenResults). The same read rules: a blocked tracker's rows are left out,
     * a private one is not named, a draft event is not named. A puzzle a competition keeps secret right now (its name
     * or its picture - PuzzleSecrecy) gives no row at all, for anybody: the page names the puzzle, so a row would tell
     * a co-puzzler that their tracker tested it - the "Hidden for now" block keeps showing it, unnamed.
     *
     * @return list<HiddenResultRow> soonest first
     */
    public function ofPuzzleFor(string $playerId, string $puzzleId): array
    {
        if (Uuid::isValid($playerId) === false || Uuid::isValid($puzzleId) === false) {
            return [];
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('hidden.player_id');
        $trackerPrivate = $this->privateProfileAccess->sqlIsPrivate('tracker');
        $roundZone = RoundTimezone::sqlResolve('round.timezone', 'c.location_country_code', 'cs.location_country_code');
        $eventShown = '(hidden.player_id = :playerId OR ' . IsCompetitionPubliclyVisible::SQL_CONDITION . ')';
        $notSecret = PuzzleSecrecy::sqlNotSecret('puzzle');

        // A round whose day is not known yet releases at the last day of its week (RoundDay)
        $roundStart = RoundDay::sqlLatestStart('round');
        $query = <<<SQL
SELECT
    hidden.id,
    hidden.player_id,
    tracker.name AS tracker_name,
    tracker.code AS tracker_code,
    {$trackerPrivate} AS tracker_private,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.pieces_count,
    puzzle.image AS puzzle_image,
    NULL AS manufacturer_name,
    hidden.kind,
    hidden.payload ->> 'time' AS time,
    (hidden.payload ->> 'pieces_placed')::int AS pieces_placed,
    (hidden.payload ->> 'time_limit_minutes')::int AS time_limit_minutes,
    (hidden.payload ->> 'first_attempt')::boolean AS first_attempt,
    1 + jsonb_array_length(COALESCE(hidden.payload -> 'group_players', '[]'::jsonb)) AS group_size,
    hidden.payload ->> 'finished_at' AS finished_at,
    COALESCE({$roundStart}, hidden.release_at) AS release_at,
    hidden.timezone,
    CASE WHEN {$eventShown} THEN round.id END AS round_id,
    CASE WHEN {$eventShown} THEN round.name END AS round_name,
    CASE WHEN {$eventShown} THEN round.generated_name END AS round_generated_name,
    CASE WHEN {$eventShown} THEN c.name END AS competition_name,
    CASE WHEN round.id IS NOT NULL THEN {$roundZone} END AS round_timezone,
    hidden.status,
    hidden.failure
FROM hidden_result hidden
INNER JOIN player tracker ON tracker.id = hidden.player_id
INNER JOIN puzzle ON puzzle.id = hidden.puzzle_id
LEFT JOIN competition_round round ON round.id = hidden.release_round_id
LEFT JOIN competition c ON c.id = round.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE hidden.puzzle_id = :puzzleId
    AND (
        hidden.player_id = :playerId
        OR hidden.member_player_ids @> jsonb_build_array(CAST(:playerId AS text))
    )
    AND {$notSecret}
    {$notHidden}
ORDER BY (hidden.status = 'needs_attention') DESC, COALESCE({$roundStart}, hidden.release_at), hidden.id
SQL;

        /** @var list<array{id: string, player_id: string, tracker_name: null|string, tracker_code: string, tracker_private: bool, puzzle_id: string, puzzle_name: string, pieces_count: int, puzzle_image: null|string, manufacturer_name: null|string, kind: string, time: null|string, pieces_placed: null|int|string, time_limit_minutes: null|int|string, first_attempt: null|bool, group_size: int|string, finished_at: null|string, release_at: string, timezone: null|string, round_id: null|string, round_name: null|string, round_generated_name: null|string, competition_name: null|string, round_timezone: null|string, status: string, failure: null|string}> $rows */
        $rows = $this->database->executeQuery($query, [
            'playerId' => strtolower($playerId),
            'puzzleId' => strtolower($puzzleId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        return array_map(static fn (array $row): HiddenResultRow => HiddenResultRow::fromDatabaseRow($row, $playerId), $rows);
    }

    public const array EXPORT_COLUMNS = ['hidden_result_id', 'puzzle_id', 'puzzle_name', 'kind', 'time', 'pieces_placed', 'first_attempt', 'hidden_until_utc', 'timezone', 'round_id', 'status', 'created_at_utc'];

    /**
     * The data download's `hidden_results` section: the results the player hid and tracks themselves - their own data,
     * no other player named (docs/features/hidden-results.md "Lifecycle").
     *
     * @return list<array<string, scalar|null>>
     */
    public function exportableOf(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $roundStart = RoundDay::sqlLatestStart('round');
        $query = <<<SQL
SELECT
    hidden.id AS hidden_result_id,
    hidden.puzzle_id,
    puzzle.name AS puzzle_name,
    hidden.kind,
    hidden.payload ->> 'time' AS time,
    CAST(hidden.payload ->> 'pieces_placed' AS INT) AS pieces_placed,
    COALESCE(CAST(hidden.payload ->> 'first_attempt' AS BOOLEAN), false) AS first_attempt,
    TO_CHAR(COALESCE({$roundStart}, hidden.release_at), 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS hidden_until_utc,
    hidden.timezone,
    hidden.release_round_id AS round_id,
    hidden.status,
    TO_CHAR(hidden.created_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS created_at_utc
FROM hidden_result hidden
INNER JOIN puzzle ON puzzle.id = hidden.puzzle_id
LEFT JOIN competition_round round ON round.id = hidden.release_round_id
WHERE hidden.player_id = :playerId
ORDER BY hidden.created_at, hidden.id
SQL;

        $rows = [];

        /** @var array<string, scalar|null> $row */
        foreach ($this->database->executeQuery($query, ['playerId' => $playerId])->fetchAllAssociative() as $row) {
            $rows[] = $row;
        }

        return $rows;
    }
}
