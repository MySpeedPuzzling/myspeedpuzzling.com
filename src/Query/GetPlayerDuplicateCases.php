<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\AutoRemovedResult;
use SpeedPuzzling\Web\Results\DuplicateReviewCopy;
use SpeedPuzzling\Web\Results\DuplicateReviewSet;
use SpeedPuzzling\Web\Results\DuplicateSettledByOthers;
use SpeedPuzzling\Web\Results\FirstTryPerson;
use SpeedPuzzling\Web\Results\FirstTryPuzzle;
use SpeedPuzzling\Web\Services\DuplicateResults\DuplicateSets;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\DuplicateCaseStatus;
use SpeedPuzzling\Web\Value\DuplicateKind;
use SpeedPuzzling\Web\Value\DuplicateTier;
use SpeedPuzzling\Web\Value\RemovedResultSnapshot;

/**
 * The player's own duplicate cases and automatic removals, for the review page and the recap
 * (docs/features/duplicate-results.md, "Review page"). Reads the stored cases of one person plus their
 * results by id - a case whose copy is gone already is left out (the detection closes it). Cases that share a
 * result come as one set (DuplicateSets): a result saved three times is one card with three copies.
 *
 * People of a pair/team the viewer may not see are masked like on the first-try conflicts: a private player
 * without the viewer on their allow list, or one the viewer blocked, is "a puzzler".
 */
readonly final class GetPlayerDuplicateCases
{
    public const int AUTO_REMOVED_DAYS = 90;
    public const int SETTLED_BY_OTHERS_DAYS = 14;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @return list<DuplicateReviewSet> the likely ones first (Tier A/B), then Tier C; newest first within
     */
    public function openOf(string $playerId): array
    {
        return $this->sets($playerId, null);
    }

    /**
     * The set with this result in it - the recap right after saving it. The whole set, also copies linked to
     * this result only through another copy.
     *
     * @return list<DuplicateReviewSet>
     */
    public function openOfTime(string $playerId, string $timeId): array
    {
        return $this->sets($playerId, $timeId);
    }

    /**
     * Copies of the player's results removed automatically in the last 90 days and not brought back.
     *
     * @return list<AutoRemovedResult> newest first
     */
    public function autoRemovalsOf(string $playerId): array
    {
        $query = <<<SQL
SELECT
    removal.id,
    removal.kept_time_id,
    removal.removed_at,
    removal.snapshot,
    COALESCE(puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > CAST(:now AS TIMESTAMP), false) AS puzzle_image_hidden
FROM result_auto_removal removal
LEFT JOIN puzzle ON puzzle.id = CAST(removal.snapshot->>'puzzle_id' AS UUID)
WHERE removal.player_id = :playerId
    AND removal.undone_at IS NULL
    AND removal.removed_at > :since
ORDER BY removal.removed_at DESC, removal.id
SQL;

        /** @var list<array{id: string, kept_time_id: string, removed_at: string, snapshot: string, puzzle_image_hidden: bool}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'playerId' => $playerId,
            'since' => $this->clock->now()->modify('-' . self::AUTO_REMOVED_DAYS . ' days')->format('Y-m-d H:i:s'),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return array_map(static function (array $row): AutoRemovedResult {
            /** @var array<string, mixed> $data */
            $data = json_decode($row['snapshot'], true, flags: JSON_THROW_ON_ERROR);
            $snapshot = RemovedResultSnapshot::fromArray($data);

            return new AutoRemovedResult(
                removalId: $row['id'],
                puzzleId: $snapshot->puzzleId,
                puzzleName: $snapshot->puzzleName,
                secondsToSolve: $snapshot->secondsToSolve,
                solvedAt: $snapshot->finishedAt ?? $snapshot->trackedAt,
                datePrecision: $snapshot->finishedAt === null ? DatePrecision::Day : $snapshot->finishedAtPrecision,
                savedAt: $snapshot->trackedAt,
                removedAt: new DateTimeImmutable($row['removed_at']),
                keptTimeId: $row['kept_time_id'],
                imageHidden: $row['puzzle_image_hidden'],
            );
        }, $rows);
    }

    /**
     * The player's cases settled in the last days by somebody else deleting their copy: closed (copy deleted, or gone
     * because a copy was deleted elsewhere), one of the two results no longer there, and the missing one saved by
     * another person (only a copy's tracker can delete it). One per kept result - cases sharing it are one set.
     * The suspicious flag plays no part: these are the player's own results, named to the player only.
     *
     * @return list<DuplicateSettledByOthers>
     */
    public function settledByOthersOf(string $playerId): array
    {
        $query = <<<SQL
SELECT
    c.time_a_id,
    c.time_b_id,
    c.resolved_at,
    c.snapshot,
    a.id IS NOT NULL AS a_exists,
    COALESCE(puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > CAST(:now AS TIMESTAMP), false) AS puzzle_image_hidden
FROM result_duplicate_case c
LEFT JOIN puzzle ON puzzle.id = CAST(c.snapshot->>'puzzle_id' AS UUID)
LEFT JOIN puzzle_solving_time a ON a.id = c.time_a_id
LEFT JOIN puzzle_solving_time b ON b.id = c.time_b_id
WHERE c.player_id = :playerId
    AND c.status IN (:statuses)
    AND c.resolved_at > :since
    AND (a.id IS NULL) <> (b.id IS NULL)
ORDER BY c.resolved_at DESC, c.id
SQL;

        /** @var list<array{time_a_id: string, time_b_id: string, resolved_at: string, snapshot: string, a_exists: bool, puzzle_image_hidden: bool}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'playerId' => $playerId,
            'statuses' => [DuplicateCaseStatus::CopyDeleted->value, DuplicateCaseStatus::Gone->value],
            'since' => $this->clock->now()->modify('-' . self::SETTLED_BY_OTHERS_DAYS . ' days')->format('Y-m-d H:i:s'),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ], [
            'statuses' => ArrayParameterType::STRING,
        ]);

        $settled = [];

        foreach ($rows as $row) {
            /** @var array<string, mixed> $snapshot */
            $snapshot = json_decode($row['snapshot'], true, flags: JSON_THROW_ON_ERROR);
            $deletedSide = $row['a_exists'] ? 'b' : 'a';
            $keptTimeId = $row['a_exists'] ? $row['time_a_id'] : $row['time_b_id'];
            $deletedTracker = $snapshot['tracker_' . $deletedSide] ?? null;
            $deletedTrackerId = is_array($deletedTracker) && is_string($deletedTracker['id'] ?? null) ? $deletedTracker['id'] : null;

            // Deleted by the player themselves (their own copy), or nobody we can tell: nothing to explain
            if ($deletedTrackerId === null || strtolower($deletedTrackerId) === strtolower($playerId) || isset($settled[$keptTimeId])) {
                continue;
            }

            $puzzleId = $snapshot['puzzle_id'] ?? null;
            $puzzleName = $snapshot['puzzle_name'] ?? null;

            if (!is_string($puzzleId) || !is_string($puzzleName)) {
                continue;
            }

            $seconds = $snapshot['seconds'] ?? null;
            $day = $snapshot['day_' . ($row['a_exists'] ? 'a' : 'b')] ?? null;

            $settled[$keptTimeId] = new DuplicateSettledByOthers(
                puzzleId: $puzzleId,
                puzzleName: $puzzleName,
                secondsToSolve: is_int($seconds) ? $seconds : null,
                solvedDay: is_string($day) ? new DateTimeImmutable($day) : null,
                settledAt: new DateTimeImmutable($row['resolved_at']),
                keptTimeId: $keptTimeId,
                imageHidden: $row['puzzle_image_hidden'],
            );
        }

        return array_values($settled);
    }

    /**
     * @return list<DuplicateReviewSet>
     */
    private function sets(string $playerId, null|string $timeId): array
    {
        $query = <<<SQL
SELECT
    c.id AS case_id,
    c.tier,
    c.kind,
    c.time_a_id,
    c.time_b_id,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.pieces_count AS puzzle_pieces_count,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > CAST(:now AS TIMESTAMP) THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > CAST(:now AS TIMESTAMP) THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    COALESCE(puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > CAST(:now AS TIMESTAMP), false) AS puzzle_image_hidden,
    manufacturer.name AS manufacturer_name
FROM result_duplicate_case c
INNER JOIN puzzle_solving_time a ON a.id = c.time_a_id
INNER JOIN puzzle_solving_time b ON b.id = c.time_b_id
INNER JOIN puzzle ON puzzle.id = a.puzzle_id
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE c.player_id = :playerId
    AND c.status = :open
ORDER BY CASE c.tier WHEN :certain THEN 0 WHEN :strong THEN 1 ELSE 2 END, b.tracked_at DESC, c.id
SQL;

        /** @var list<array{case_id: string, tier: string, kind: string, time_a_id: string, time_b_id: string, puzzle_id: string, puzzle_name: string, puzzle_pieces_count: int, puzzle_image: null|string, puzzle_image_ratio: null|float|string, puzzle_image_hidden: bool, manufacturer_name: string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'playerId' => $playerId,
            'open' => DuplicateCaseStatus::Open->value,
            'certain' => DuplicateTier::Certain->value,
            'strong' => DuplicateTier::Strong->value,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        // The first case of a set is its strongest and newest - the rows come ordered so
        $sets = [];

        foreach (DuplicateSets::group(self::pairs($rows)) as $keys) {
            $setRows = array_map(static fn (int $key): array => $rows[$key], $keys);

            if ($timeId === null || in_array(strtolower($timeId), DuplicateSets::timeIdsOf(self::pairs($setRows)), true)) {
                $sets[] = $setRows;
            }
        }

        if ($sets === []) {
            return [];
        }

        $copies = $this->copies(DuplicateSets::timeIdsOf(self::pairs(array_merge(...$sets))));
        $result = [];

        foreach ($sets as $setRows) {
            $strongest = $setRows[0];
            $setCopies = [];

            foreach (DuplicateSets::timeIdsOf(self::pairs($setRows)) as $setTimeId) {
                if (isset($copies[$setTimeId])) {
                    $setCopies[] = $copies[$setTimeId];
                }
            }

            if (count($setCopies) < 2) {
                continue;
            }

            $caseIds = array_map(static fn (array $row): string => $row['case_id'], $setRows);
            assert($caseIds !== []);

            usort($setCopies, static fn (DuplicateReviewCopy $a, DuplicateReviewCopy $b): int => [$a->trackedAt, $a->timeId] <=> [$b->trackedAt, $b->timeId]);

            $result[] = new DuplicateReviewSet(
                caseIds: $caseIds,
                tier: DuplicateTier::from($strongest['tier']),
                kind: DuplicateKind::from($strongest['kind']),
                puzzle: new FirstTryPuzzle(
                    puzzleId: $strongest['puzzle_id'],
                    name: $strongest['puzzle_name'],
                    manufacturerName: $strongest['manufacturer_name'],
                    piecesCount: $strongest['puzzle_pieces_count'],
                    image: $strongest['puzzle_image'],
                    imageRatio: $strongest['puzzle_image_ratio'] !== null ? (float) $strongest['puzzle_image_ratio'] : null,
                    imageHidden: $strongest['puzzle_image_hidden'],
                ),
                copies: $setCopies,
            );
        }

        return $result;
    }

    /**
     * @param list<array{time_a_id: string, time_b_id: string, ...}> $rows
     * @return list<array{string, string}>
     */
    private static function pairs(array $rows): array
    {
        return array_map(static fn (array $row): array => [$row['time_a_id'], $row['time_b_id']], $rows);
    }

    /**
     * @param list<string> $timeIds
     * @return array<string, DuplicateReviewCopy>
     */
    private function copies(array $timeIds): array
    {
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('participant_player');

        $query = <<<SQL
SELECT
    pst.id AS time_id,
    pst.player_id AS tracker_id,
    COALESCE(pst.finished_at, pst.tracked_at) AS solved_at,
    pst.finished_at_precision,
    pst.tracked_at,
    pst.seconds_to_solve,
    pst.comment,
    pst.finished_puzzle_photo,
    pst.first_attempt,
    pst.unboxed,
    -- A series-level time (a series pick without an edition) is the series' result: its name stands for the event
    COALESCE(competition.name, cs.name) AS competition_name,
    participant.player_id AS participant_player_id,
    participant.guest_name AS participant_guest_name,
    participant_player.code AS participant_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE participant_player.name END AS participant_name,
    COALESCE({$isPrivate}, false) AS participant_private
FROM puzzle_solving_time pst
LEFT JOIN competition ON competition.id = pst.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, pst.competition_series_id)
INNER JOIN LATERAL (
    SELECT pst.player_id AS player_id, CAST(NULL AS VARCHAR) AS guest_name, 0 AS position
    WHERE pst.puzzling_team_id IS NULL
    UNION ALL
    SELECT member.player_id, member.guest_name, CASE WHEN member.player_id = pst.player_id THEN 0 ELSE member.position + 1 END
    FROM puzzling_team_member member
    WHERE member.team_id = pst.puzzling_team_id
) participant ON TRUE
LEFT JOIN player participant_player ON participant_player.id = participant.player_id
WHERE pst.id IN (:timeIds)
ORDER BY pst.id, participant.position
SQL;

        /** @var list<array{time_id: string, tracker_id: string, solved_at: string, finished_at_precision: null|string, tracked_at: string, seconds_to_solve: null|int, comment: null|string, finished_puzzle_photo: null|string, first_attempt: bool, unboxed: bool, competition_name: null|string, participant_player_id: null|string, participant_guest_name: null|string, participant_code: null|string, participant_name: null|string, participant_private: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            $query,
            ['timeIds' => array_values(array_unique($timeIds))],
            ['timeIds' => ArrayParameterType::STRING],
        );

        /** @var array<string, array{row: array{time_id: string, tracker_id: string, solved_at: string, finished_at_precision: null|string, tracked_at: string, seconds_to_solve: null|int, comment: null|string, finished_puzzle_photo: null|string, first_attempt: bool, unboxed: bool, competition_name: null|string}, people: list<FirstTryPerson>}> $collected */
        $collected = [];

        foreach ($rows as $row) {
            $collected[$row['time_id']] ??= ['row' => $row, 'people' => []];

            $masked = $this->hiddenPlayers->isHidden($row['participant_player_id']) || $row['participant_private'];

            $collected[$row['time_id']]['people'][] = new FirstTryPerson(
                playerId: $row['participant_player_id'],
                name: $masked ? null : $row['participant_name'],
                code: $masked ? null : $row['participant_code'],
                guestName: $row['participant_guest_name'],
                masked: $masked,
            );
        }

        $copies = [];

        foreach ($collected as $timeId => ['row' => $row, 'people' => $people]) {
            $copies[$timeId] = new DuplicateReviewCopy(
                timeId: $timeId,
                trackerId: $row['tracker_id'],
                solvedAt: new DateTimeImmutable($row['solved_at']),
                datePrecision: DatePrecision::ofStored($row['finished_at_precision']),
                trackedAt: new DateTimeImmutable($row['tracked_at']),
                secondsToSolve: $row['seconds_to_solve'],
                comment: $row['comment'],
                finishedPuzzlePhoto: $row['finished_puzzle_photo'],
                firstAttempt: $row['first_attempt'],
                unboxed: $row['unboxed'],
                competitionName: $row['competition_name'],
                people: $people,
            );
        }

        return $copies;
    }
}
