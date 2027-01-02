<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

/**
 * THE reader of a player's unlisted puzzles (docs/features/data-import/unlisted-puzzles.md) - for their own pages
 * only. **Every statement is bound to the owner** (`WHERE player_id = :ownerPlayerId`), and the callers pass the
 * signed-in player's id, never one from an address: nobody else's unlisted puzzle can be read through here, and no
 * other query reads these tables (UnlistedDataCoverageTest).
 */
readonly final class GetUnlistedPuzzles
{
    /**
     * On the list: an unlisted puzzle that is not paired, or a paired one something unlisted is still left on.
     */
    private const string SQL_LISTED = <<<SQL
(
    unlisted_puzzle.paired_at IS NULL
    OR EXISTS (SELECT 1 FROM unlisted_result left_result WHERE left_result.unlisted_puzzle_id = unlisted_puzzle.id AND left_result.converted_at IS NULL)
    OR EXISTS (SELECT 1 FROM unlisted_ownership left_mark WHERE left_mark.unlisted_puzzle_id = unlisted_puzzle.id AND left_mark.converted_at IS NULL)
)
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * A page of the player's list, the suggested ones first, then by name; `$firstId`, the one just added, before all. One
     * statement.
     *
     * @return list<array{id: string, name: string, brandText: null|string, piecesCount: null|int, results: int, owned: bool, wishList: bool, suggested: bool, paired: bool, pictureThumbnailPath: null|string}>
     */
    public function page(string $ownerPlayerId, int $limit, int $offset, null|string $firstId = null): array
    {
        if (Uuid::isValid($ownerPlayerId) === false) {
            return [];
        }

        $listed = self::SQL_LISTED;
        $atHome = OwnedCollectionItem::joinedCondition('own_collection');

        /** @var list<array{id: string, name: string, brand_text: null|string, pieces_count: null|int, results: int, owned: bool, wish_list: bool, suggested: bool, paired: bool, picture_thumbnail_path: null|string}> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT
    unlisted_puzzle.id,
    unlisted_puzzle.name,
    unlisted_puzzle.brand_text,
    unlisted_puzzle.pieces_count,
    (SELECT COUNT(*) FROM unlisted_result result WHERE result.unlisted_puzzle_id = unlisted_puzzle.id AND result.converted_at IS NULL) AS results,
    EXISTS (
        SELECT 1
        FROM unlisted_ownership mark
        LEFT JOIN collection own_collection ON own_collection.id = mark.collection_id
        WHERE mark.unlisted_puzzle_id = unlisted_puzzle.id
            AND mark.converted_at IS NULL
            AND (mark.kind = 'owned' OR (mark.kind = 'in_collection' AND {$atHome}))
    ) AS owned,
    EXISTS (SELECT 1 FROM unlisted_ownership mark WHERE mark.unlisted_puzzle_id = unlisted_puzzle.id AND mark.kind = 'wish_list' AND mark.converted_at IS NULL) AS wish_list,
    unlisted_puzzle.suggested_puzzle_id IS NOT NULL AND unlisted_puzzle.paired_at IS NULL AS suggested,
    unlisted_puzzle.paired_at IS NOT NULL AS paired,
    unlisted_puzzle.picture_thumbnail_path
FROM unlisted_puzzle
WHERE unlisted_puzzle.player_id = :ownerPlayerId
    AND {$listed}
ORDER BY (unlisted_puzzle.id = CAST(:firstId AS UUID)) IS TRUE DESC, (unlisted_puzzle.suggested_puzzle_id IS NOT NULL AND unlisted_puzzle.paired_at IS NULL) DESC, LOWER(unlisted_puzzle.name), unlisted_puzzle.id
LIMIT :limit OFFSET :offset
SQL, ['ownerPlayerId' => $ownerPlayerId, 'limit' => max(1, $limit), 'offset' => max(0, $offset), 'firstId' => $firstId !== null && Uuid::isValid($firstId) ? $firstId : null])->fetchAllAssociative();

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'name' => $row['name'],
            'brandText' => $row['brand_text'],
            'piecesCount' => $row['pieces_count'],
            'results' => $row['results'],
            'owned' => $row['owned'],
            'wishList' => $row['wish_list'],
            'suggested' => $row['suggested'],
            'paired' => $row['paired'],
            'pictureThumbnailPath' => $row['picture_thumbnail_path'],
        ], $rows);
    }

    /**
     * The ones the player put into this collection of theirs by hand (null = the main one), the latest first, and how many
     * there are. An imported "I own it" names no collection of the site and is on no collection's page. One statement.
     *
     * @return array{total: int, puzzles: list<array{id: string, name: string, brandText: null|string, piecesCount: null|int, pictureThumbnailPath: null|string}>}
     */
    public function inCollection(string $ownerPlayerId, null|string $collectionId, int $limit): array
    {
        if (Uuid::isValid($ownerPlayerId) === false || ($collectionId !== null && Uuid::isValid($collectionId) === false)) {
            return ['total' => 0, 'puzzles' => []];
        }

        /** @var list<array{id: string, name: string, brand_text: null|string, pieces_count: null|int, picture_thumbnail_path: null|string, total: int}> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT
    unlisted_puzzle.id,
    unlisted_puzzle.name,
    unlisted_puzzle.brand_text,
    unlisted_puzzle.pieces_count,
    unlisted_puzzle.picture_thumbnail_path,
    COUNT(*) OVER () AS total
FROM unlisted_puzzle
JOIN unlisted_ownership mark ON mark.unlisted_puzzle_id = unlisted_puzzle.id
WHERE unlisted_puzzle.player_id = :ownerPlayerId
    AND mark.kind = 'in_collection'
    AND mark.collection_id IS NOT DISTINCT FROM CAST(:collectionId AS UUID)
    AND mark.converted_at IS NULL
ORDER BY mark.created_at DESC, unlisted_puzzle.id DESC
LIMIT :limit
SQL, ['ownerPlayerId' => $ownerPlayerId, 'collectionId' => $collectionId, 'limit' => max(1, $limit)])->fetchAllAssociative();

        return [
            'total' => $rows[0]['total'] ?? 0,
            'puzzles' => array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'name' => $row['name'],
                'brandText' => $row['brand_text'],
                'piecesCount' => $row['pieces_count'],
                'pictureThumbnailPath' => $row['picture_thumbnail_path'],
            ], $rows),
        ];
    }

    /**
     * The player's own collections (never the main one) that hold such a puzzle - what the question before deleting one of
     * them says. One statement.
     *
     * @return list<string> collection ids
     */
    public function collectionsWithSome(string $ownerPlayerId): array
    {
        if (Uuid::isValid($ownerPlayerId) === false) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->executeQuery(<<<SQL
SELECT DISTINCT mark.collection_id
FROM unlisted_ownership mark
WHERE mark.player_id = :ownerPlayerId
    AND mark.kind = 'in_collection'
    AND mark.collection_id IS NOT NULL
    AND mark.converted_at IS NULL
SQL, ['ownerPlayerId' => $ownerPlayerId])->fetchFirstColumn();

        return $ids;
    }

    /**
     * Whether the player has anything on their list (or matched since `$matchedSince`) - what the menu asks (ViewerUnlistedPuzzles remembers the answer).
     * One statement, by the index of the player.
     */
    public function has(string $ownerPlayerId, DateTimeImmutable $matchedSince): bool
    {
        if (Uuid::isValid($ownerPlayerId) === false) {
            return false;
        }

        $listed = self::SQL_LISTED;

        return (bool) $this->database->executeQuery(<<<SQL
SELECT EXISTS (
    SELECT 1
    FROM unlisted_puzzle
    WHERE unlisted_puzzle.player_id = :ownerPlayerId
        -- … or a match young enough to be taken back: its page is reached from the list
        AND ({$listed} OR unlisted_puzzle.paired_at >= :matchedSince)
)
SQL, ['ownerPlayerId' => $ownerPlayerId, 'matchedSince' => $matchedSince->format('Y-m-d H:i:s')])->fetchOne();
    }

    /**
     * Of these rows of the player's imports, the ones whose unlisted result or mark was matched since - it is a
     * real result or puzzle of the profile now, so an Undo of the import leaves the row (the match's own Undo is
     * first). One statement.
     *
     * @param list<string> $importRowIds
     *
     * @return list<string> row ids
     */
    public function matchedImportRows(string $ownerPlayerId, array $importRowIds): array
    {
        $importRowIds = array_values(array_unique(array_map(strtolower(...), array_filter($importRowIds, Uuid::isValid(...)))));

        if (Uuid::isValid($ownerPlayerId) === false || $importRowIds === []) {
            return [];
        }

        /** @var list<string> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT result.import_row_id
FROM unlisted_result result
WHERE result.player_id = :ownerPlayerId
    AND result.import_row_id IN (:importRowIds)
    AND result.converted_at IS NOT NULL
UNION
SELECT mark.import_row_id
FROM unlisted_ownership mark
WHERE mark.player_id = :ownerPlayerId
    AND mark.import_row_id IN (:importRowIds)
    AND mark.converted_at IS NOT NULL
SQL, ['ownerPlayerId' => $ownerPlayerId, 'importRowIds' => $importRowIds], ['importRowIds' => ArrayParameterType::STRING])->fetchFirstColumn();

        return $rows;
    }

    /**
     * The numbers above the list - and, with `$matchedSince`, the puzzles that left it because everything of them
     * was matched since then (their page still holds the match's Undo), the latest first, at most 50. One statement.
     *
     * @return array{puzzles: int, results: int, suggested: int, hasImports: bool, matched: list<array{id: string, name: string, pairedAt: DateTimeImmutable}>}
     */
    public function summary(string $ownerPlayerId, null|DateTimeImmutable $matchedSince = null): array
    {
        if (Uuid::isValid($ownerPlayerId) === false) {
            return ['puzzles' => 0, 'results' => 0, 'suggested' => 0, 'hasImports' => false, 'matched' => []];
        }

        $listed = self::SQL_LISTED;

        $notListed = str_replace(['unlisted_puzzle.', 'left_result', 'left_mark'], ['matched.', 'matched_result', 'matched_mark'], $listed);

        /** @var false|array{puzzles: int, results: int, suggested: int, has_imports: bool, matched: null|string} $row */
        $row = $this->database->executeQuery(<<<SQL
SELECT
    (
        SELECT json_agg(json_build_object('id', recent.id, 'name', recent.name, 'pairedAt', recent.paired_at) ORDER BY recent.paired_at DESC, recent.id)
        FROM (
            SELECT matched.id, matched.name, matched.paired_at
            FROM unlisted_puzzle matched
            WHERE matched.player_id = :ownerPlayerId
                AND CAST(:matchedSince AS TIMESTAMP) IS NOT NULL
                AND matched.paired_at >= CAST(:matchedSince AS TIMESTAMP)
                AND NOT {$notListed}
            ORDER BY matched.paired_at DESC, matched.id
            LIMIT 50
        ) recent
    ) AS matched,
    -- "Your imports" is a level above the list only for a player who has one
    EXISTS (SELECT 1 FROM data_import WHERE data_import.player_id = :ownerPlayerId AND data_import.status <> 'discarded') AS has_imports,
    COUNT(*) AS puzzles,
    COALESCE(SUM((SELECT COUNT(*) FROM unlisted_result result WHERE result.unlisted_puzzle_id = unlisted_puzzle.id AND result.converted_at IS NULL)), 0)::int AS results,
    COUNT(*) FILTER (WHERE unlisted_puzzle.suggested_puzzle_id IS NOT NULL AND unlisted_puzzle.paired_at IS NULL) AS suggested
FROM unlisted_puzzle
WHERE unlisted_puzzle.player_id = :ownerPlayerId
    AND {$listed}
SQL, ['ownerPlayerId' => $ownerPlayerId, 'matchedSince' => $matchedSince?->format('Y-m-d H:i:s')])->fetchAssociative();

        if ($row === false) {
            return ['puzzles' => 0, 'results' => 0, 'suggested' => 0, 'hasImports' => false, 'matched' => []];
        }

        $matched = [];

        foreach ($row['matched'] === null ? [] : (array) json_decode($row['matched'], true) as $puzzle) {
            if (is_array($puzzle) && is_string($puzzle['id'] ?? null) && is_string($puzzle['name'] ?? null) && is_string($puzzle['pairedAt'] ?? null)) {
                $matched[] = ['id' => $puzzle['id'], 'name' => $puzzle['name'], 'pairedAt' => new DateTimeImmutable($puzzle['pairedAt'])];
            }
        }

        return ['puzzles' => $row['puzzles'], 'results' => $row['results'], 'suggested' => $row['suggested'], 'hasImports' => $row['has_imports'], 'matched' => $matched];
    }

    /**
     * One unlisted puzzle of the player with everything on it: what the file said, its results and marks - unlisted,
     * or what they became -, the file it came from, its pairings. Four statements.
     *
     * @return array{
     *     id: string, name: string, brandText: null|string, piecesCount: null|int, eans: list<string>, brandCodes: list<string>,
     *     pictureUrl: null|string, picturePath: null|string, pictureThumbnailPath: null|string, addedByHand: bool, hasImports: bool, createdAt: DateTimeImmutable, fileName: null|string, importId: null|string,
     *     pairedPuzzleId: null|string, pairedAt: null|DateTimeImmutable, suggestedPuzzleId: null|string, unlistedLeft: int,
     *     results: list<array{id: string, seconds: null|int, solvedOn: null|string, solvedAt: null|DateTimeImmutable, datePrecision: null|string, type: string, people: list<string>, firstAttempt: null|bool, withoutBox: bool, comment: null|string, unlisted: bool, solvingTimeId: null|string, keptReason: null|string, byHand: bool}>,
     *     marks: list<array{id: string, kind: string, comment: null|string, collectionLabel: null|string, unlisted: bool, keptReason: null|string}>,
     *     pairings: list<array{id: string, puzzleId: string, state: string, startedAt: DateTimeImmutable, finishedAt: null|DateTimeImmutable, undoneAt: null|DateTimeImmutable, resultsAdded: int, resultsAlreadyYours: int, resultsKept: int, itemsAdded: int, itemsAlreadyYours: int, resultsTakenBack: int, resultsKeptByUndo: int, waitsForTomorrow: bool}>
     * }
     *
     * @throws UnlistedPuzzleNotFound
     */
    public function one(string $ownerPlayerId, string $unlistedPuzzleId): array
    {
        if (Uuid::isValid($ownerPlayerId) === false || Uuid::isValid($unlistedPuzzleId) === false) {
            throw new UnlistedPuzzleNotFound();
        }

        $parameters = ['ownerPlayerId' => $ownerPlayerId, 'unlistedPuzzleId' => $unlistedPuzzleId];

        /** @var false|array{id: string, name: string, brand_text: null|string, pieces_count: null|int, eans: string, brand_codes: string, picture_url: null|string, picture_path: null|string, picture_thumbnail_path: null|string, added_by_hand: bool, has_imports: bool, created_at: string, file_name: null|string, import_id: null|string, paired_puzzle_id: null|string, paired_at: null|string, suggested_puzzle_id: null|string} $puzzle */
        $puzzle = $this->database->executeQuery(<<<SQL
SELECT
    unlisted_puzzle.id,
    unlisted_puzzle.name,
    unlisted_puzzle.brand_text,
    unlisted_puzzle.pieces_count,
    unlisted_puzzle.eans,
    unlisted_puzzle.brand_codes,
    unlisted_puzzle.picture_url,
    unlisted_puzzle.picture_path,
    unlisted_puzzle.picture_thumbnail_path,
    unlisted_puzzle.created_by_import_id IS NULL AS added_by_hand,
    EXISTS (SELECT 1 FROM data_import own_import WHERE own_import.player_id = :ownerPlayerId AND own_import.status <> 'discarded') AS has_imports,
    unlisted_puzzle.created_at,
    -- The file it came from - the player's own import only
    data_import.file_name,
    data_import.id AS import_id,
    unlisted_puzzle.paired_puzzle_id,
    unlisted_puzzle.paired_at,
    CASE WHEN unlisted_puzzle.paired_at IS NULL THEN unlisted_puzzle.suggested_puzzle_id END AS suggested_puzzle_id
FROM unlisted_puzzle
LEFT JOIN data_import ON data_import.id = unlisted_puzzle.created_by_import_id
    AND data_import.player_id = unlisted_puzzle.player_id
    AND data_import.status <> 'discarded'
WHERE unlisted_puzzle.id = :unlistedPuzzleId
    AND unlisted_puzzle.player_id = :ownerPlayerId
SQL, $parameters)->fetchAssociative();

        if ($puzzle === false) {
            throw new UnlistedPuzzleNotFound();
        }

        /** @var list<array{id: string, seconds_to_solve: null|int, solved_on: null|string, date_precision: null|string, puzzling_type: string, people: string, first_attempt: null|bool, without_box: bool, comment: null|string, converted_at: null|string, converted_solving_time_id: null|string, kept_reason: null|string, by_hand: bool}> $results */
        $results = $this->database->executeQuery(<<<SQL
SELECT
    result.id,
    result.seconds_to_solve,
    result.solved_on,
    result.date_precision,
    result.puzzling_type,
    result.people,
    result.first_attempt,
    COALESCE(import_row.parsed -> 'withoutBox' = 'true'::jsonb, FALSE) AS without_box,
    result.comment,
    result.converted_at,
    result.converted_solving_time_id,
    result.kept_reason,
    result.import_row_id IS NULL AS by_hand
FROM unlisted_result result
-- "Without the box picture" has no column of its own: the row of the file still says it
LEFT JOIN data_import_row import_row ON import_row.id = result.import_row_id
WHERE result.unlisted_puzzle_id = :unlistedPuzzleId
    AND result.player_id = :ownerPlayerId
ORDER BY result.solved_on NULLS LAST, result.row_number, result.id
SQL, $parameters)->fetchAllAssociative();

        /** @var list<array{id: string, kind: string, comment: null|string, collection_label: null|string, converted_at: null|string, kept_reason: null|string}> $marks */
        $marks = $this->database->executeQuery(<<<SQL
SELECT mark.id, mark.kind, mark.comment, COALESCE(own_collection.name, mark.collection_label) AS collection_label, mark.converted_at, mark.kept_reason
FROM unlisted_ownership mark
LEFT JOIN collection own_collection ON own_collection.id = mark.collection_id
    AND own_collection.player_id = mark.player_id
WHERE mark.unlisted_puzzle_id = :unlistedPuzzleId
    AND mark.player_id = :ownerPlayerId
ORDER BY mark.kind, mark.id
SQL, $parameters)->fetchAllAssociative();

        /** @var list<array{id: string, puzzle_id: string, state: string, started_at: string, finished_at: null|string, undone_at: null|string, results_added: int, results_already_yours: int, results_kept: int, items_added: int, items_already_yours: int, results_taken_back: int, results_kept_by_undo: int, waits_for_tomorrow: bool}> $pairings */
        $pairings = $this->database->executeQuery(<<<SQL
SELECT
    pairing.id, pairing.puzzle_id, pairing.state, pairing.started_at, pairing.finished_at, pairing.undone_at,
    pairing.results_added, pairing.results_already_yours, pairing.results_kept, pairing.items_added,
    pairing.items_already_yours, pairing.results_taken_back, pairing.results_kept_by_undo,
    pairing.daily_limit_reached_at IS NOT NULL AS waits_for_tomorrow
FROM unlisted_pairing pairing
WHERE pairing.unlisted_puzzle_id = :unlistedPuzzleId
    AND pairing.player_id = :ownerPlayerId
ORDER BY pairing.started_at DESC, pairing.id DESC
LIMIT 5
SQL, $parameters)->fetchAllAssociative();

        $unlistedLeft = 0;

        foreach ([...$results, ...$marks] as $subject) {
            $unlistedLeft += $subject['converted_at'] === null ? 1 : 0;
        }

        return [
            'id' => $puzzle['id'],
            'name' => $puzzle['name'],
            'brandText' => $puzzle['brand_text'],
            'piecesCount' => $puzzle['pieces_count'],
            'eans' => self::strings($puzzle['eans']),
            'brandCodes' => self::strings($puzzle['brand_codes']),
            'pictureUrl' => $puzzle['picture_url'],
            'picturePath' => $puzzle['picture_path'],
            'pictureThumbnailPath' => $puzzle['picture_thumbnail_path'],
            'addedByHand' => $puzzle['added_by_hand'],
            'hasImports' => $puzzle['has_imports'],
            'createdAt' => new DateTimeImmutable($puzzle['created_at']),
            'fileName' => $puzzle['file_name'],
            'importId' => $puzzle['import_id'],
            'pairedPuzzleId' => $puzzle['paired_puzzle_id'],
            'pairedAt' => $puzzle['paired_at'] === null ? null : new DateTimeImmutable($puzzle['paired_at']),
            'suggestedPuzzleId' => $puzzle['suggested_puzzle_id'],
            'unlistedLeft' => $unlistedLeft,
            'results' => array_map(static fn (array $result): array => [
                'id' => $result['id'],
                'seconds' => $result['seconds_to_solve'],
                'solvedOn' => $result['solved_on'],
                // "2024", "2024-03": the first day of it, for result_date() with the precision
                'solvedAt' => $result['solved_on'] === null ? null : new DateTimeImmutable(substr($result['solved_on'] . '-01-01', 0, 10)),
                'datePrecision' => $result['date_precision'],
                'type' => $result['puzzling_type'],
                'people' => self::strings($result['people']),
                'firstAttempt' => $result['first_attempt'],
                'withoutBox' => $result['without_box'],
                'comment' => $result['comment'],
                'unlisted' => $result['converted_at'] === null,
                'solvingTimeId' => $result['converted_at'] === null ? null : $result['converted_solving_time_id'],
                'keptReason' => $result['kept_reason'],
                // Typed by the player: it can be changed and deleted (docs/features/data-import/unlisted-puzzles.md "A solve by hand")
                'byHand' => $result['by_hand'],
            ], $results),
            'marks' => array_map(static fn (array $mark): array => [
                'id' => $mark['id'],
                'kind' => $mark['kind'],
                'comment' => $mark['comment'],
                'collectionLabel' => $mark['collection_label'],
                'unlisted' => $mark['converted_at'] === null,
                'keptReason' => $mark['kept_reason'],
            ], $marks),
            'pairings' => array_map(static fn (array $pairing): array => [
                'id' => $pairing['id'],
                'puzzleId' => $pairing['puzzle_id'],
                'state' => $pairing['state'],
                'startedAt' => new DateTimeImmutable($pairing['started_at']),
                'finishedAt' => $pairing['finished_at'] === null ? null : new DateTimeImmutable($pairing['finished_at']),
                'undoneAt' => $pairing['undone_at'] === null ? null : new DateTimeImmutable($pairing['undone_at']),
                'resultsAdded' => $pairing['results_added'],
                'resultsAlreadyYours' => $pairing['results_already_yours'],
                'resultsKept' => $pairing['results_kept'],
                'itemsAdded' => $pairing['items_added'],
                'itemsAlreadyYours' => $pairing['items_already_yours'],
                'resultsTakenBack' => $pairing['results_taken_back'],
                'resultsKeptByUndo' => $pairing['results_kept_by_undo'],
                'waitsForTomorrow' => $pairing['waits_for_tomorrow'],
            ], $pairings),
        ];
    }

    /**
     * @return list<string>
     */
    private static function strings(string $json): array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }
}
