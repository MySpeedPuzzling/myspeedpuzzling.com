<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\Export\ExportablePuzzle;
use SpeedPuzzling\Web\Results\MyData\MyDataPage;
use SpeedPuzzling\Web\Results\MyData\MyDataResultFacts;
use SpeedPuzzling\Web\Results\MyData\MyDataResultRow;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldFilterSql;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterField;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\PuzzleTextSearch;
use SpeedPuzzling\Web\Value\MyDataCriteria;
use SpeedPuzzling\Web\Value\MyDataSort;

/**
 * The signed-in player's own results as a table (docs/features/my-data.md): every result they tracked or took part
 * in - solo results by player, pair/team results through the registered membership (the index-friendly form of
 * GetExportablePuzzleSolveSummary; the tracker is a member of their team, so nothing comes twice). Own data, like the
 * export: the caller passes the id of the player who is signed in, never an id from a URL.
 *
 * - A suspicious ("needs verification") result is the player's own and is listed, with its label - nothing is ranked
 *   or counted here.
 * - A result without a tracker (an organiser's sheet, nobody's yet) has no member, so it is never anybody's row; a
 *   claimed one is read through the membership like every pair/team result.
 * - No event is shown or joined (a series pick needs nothing here) - but the one a "Link my results" link waits for
 *   (waiting_event_link, the player's own link to their event that is not public yet).
 * - The people of a pair/team result are named as the player's own profile results name them: a teammate with a
 *   private profile is masked (PrivateProfileAccess - named only when this player is on their allow list); a teammate
 *   the player blocks stays on the row, because the player took part (HiddenPlayers::sqlExcludeTeam keeps the viewer's
 *   own history whole) - so no result is left out here either.
 * - The date is `finished_at` with its precision, `tracked_at` (always a day) for a result without one.
 *
 * One statement per page whatever the number of results; filtered, sorted and paged in SQL.
 *
 * Filters and sorts by the player's own fields (docs/features/own-field-filters.md): the join, conditions and order
 * are OwnFieldFilterSql's, pasted in as it hands them - this class names nothing of the fields' storage itself.
 */
readonly final class GetMyDataResults
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private PrivateProfileAccess $privateProfileAccess,
        private string $uploadedAssetsBaseUrl,
    ) {
    }

    private const string MINE = <<<SQL
mine AS (
    SELECT pst.id
    FROM puzzle_solving_time pst
    WHERE pst.player_id = :playerId
        AND pst.puzzling_team_id IS NULL
    UNION
    SELECT pst.id
    FROM puzzling_team_member member
    INNER JOIN puzzle_solving_time pst ON pst.puzzling_team_id = member.team_id
    WHERE member.player_id = :playerId
)
SQL;

    /**
     * A row of a file made it. A solve typed by hand on a private puzzle and matched later comes through the same writer
     * without one (docs/features/data-import/unlisted-puzzles.md "A solve by hand"): that is "Typed in", never "Import".
     */
    public const string FROM_A_FILE = "(pst.created_via = 'spreadsheet_import' AND EXISTS (SELECT 1 FROM data_import_row file_row WHERE file_row.solving_time_id = pst.id))";
    public const string SOURCE = "CASE WHEN pst.created_via = 'spreadsheet_import' AND NOT " . self::FROM_A_FILE . " THEN 'form' ELSE pst.created_via END";

    /**
     * How many results the player has at all, the year of the oldest one, and what a filter could take away.
     */
    public function facts(string $playerId): MyDataResultFacts
    {
        if (Uuid::isValid($playerId) === false) {
            return new MyDataResultFacts();
        }

        $mine = self::MINE;
        $fromAFile = self::FROM_A_FILE;

        $query = <<<SQL
WITH {$mine}
SELECT
    COUNT(*) AS total,
    MIN(COALESCE(pst.finished_at, pst.tracked_at)) AS oldest,
    COUNT(DISTINCT pst.puzzling_type) AS solving_types,
    COALESCE(BOOL_OR(pst.first_attempt), false) AS first_tries,
    COALESCE(BOOL_OR({$fromAFile}), false) AS imported,
    COALESCE(BOOL_OR(btrim(pst.comment) <> ''), false) AS comments,
    COALESCE(BOOL_OR(pst.finished_puzzle_photo IS NOT NULL), false) AS photos
FROM mine
INNER JOIN puzzle_solving_time pst ON pst.id = mine.id
SQL;

        /** @var false|array{total: int|string, oldest: null|string, solving_types: int|string, first_tries: bool, imported: bool, comments: bool, photos: bool} $row */
        $row = $this->database->executeQuery($query, ['playerId' => $playerId])->fetchAssociative();

        if ($row === false) {
            return new MyDataResultFacts();
        }

        return new MyDataResultFacts(
            total: (int) $row['total'],
            oldestYear: $row['oldest'] !== null ? (int) new DateTimeImmutable($row['oldest'])->format('Y') : null,
            solvingTypes: (int) $row['solving_types'],
            hasFirstTries: $row['first_tries'],
            hasImported: $row['imported'],
            hasComments: $row['comments'],
            hasPhotos: $row['photos'],
        );
    }

    /**
     * @return MyDataPage<MyDataResultRow>
     */
    public function page(string $playerId, MyDataCriteria $criteria, null|OwnFieldFilterSql $ownFields = null): MyDataPage
    {
        if (Uuid::isValid($playerId) === false) {
            return new MyDataPage([], 0, 1);
        }

        $page = $this->fetch($playerId, $criteria, $ownFields);

        // A page behind the last row (an old link, a row deleted meanwhile): the first page instead of an empty one
        if ($page->rows === [] && $criteria->page > 1) {
            $page = $this->fetch($playerId, $criteria->onPage(1), $ownFields);
        }

        return $page;
    }

    /**
     * Whether a result of the player's is not in the list because of its filters - never one that is not theirs
     */
    public function isLeftOut(string $playerId, string $timeId, MyDataCriteria $criteria, OwnFieldFilterSql $ownFields): bool
    {
        if (Uuid::isValid($playerId) === false || Uuid::isValid($timeId) === false) {
            return false;
        }

        [$conditions, $parameters] = $this->filtering($playerId, $criteria);
        $conditions = [...$conditions, ...$ownFields->where()];

        if ($conditions === []) {
            return false;
        }

        $mine = self::MINE;
        $fits = implode("\n    AND ", $conditions);

        $query = <<<SQL
WITH {$mine}
SELECT COALESCE({$fits}, false)
FROM mine
INNER JOIN puzzle_solving_time pst ON pst.id = mine.id
INNER JOIN puzzle p ON p.id = pst.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
{$ownFields->join}
WHERE pst.id = :editedTimeId
SQL;

        $inTheList = $this->database->executeQuery(
            $query,
            [...$parameters, ...$ownFields->parameters, 'editedTimeId' => $timeId],
            $ownFields->types,
        )->fetchFirstColumn();

        // Not one row: no longer a result of the player's
        return $inTheList !== [] && in_array(true, $inTheList, true) === false;
    }

    /**
     * The counts per value of the player's countable own fields over the results every other filter leaves
     * (docs/features/own-field-filters.md F2) - one statement for all of them.
     *
     * @param list<OwnFilterField> $fields
     * @return array<string, array<string, int>> field id => raw value ('' = not filled) => results
     */
    public function ownFieldCounts(string $playerId, MyDataCriteria $criteria, OwnFieldFilterSql $ownFields, array $fields): array
    {
        if (Uuid::isValid($playerId) === false || $fields === []) {
            return [];
        }

        [$conditions, $parameters] = $this->filtering($playerId, $criteria);
        $where = $conditions === [] ? '' : 'WHERE ' . implode("\n    AND ", $conditions);

        $counts = $ownFields->countsOver(self::MINE, <<<SQL
FROM mine
    INNER JOIN puzzle_solving_time pst ON pst.id = mine.id
    INNER JOIN puzzle p ON p.id = pst.puzzle_id
    LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
    {$ownFields->join}
    {$where}
SQL, $fields);

        $rows = $this->database->executeQuery($counts['sql'], [...$parameters, ...$counts['parameters']], $counts['types'])->fetchAllAssociative();

        return OwnFieldFilterSql::countsOf($rows);
    }

    /**
     * Every filter but the own fields' - the page and the counts narrow alike.
     *
     * @return array{list<string>, array<string, mixed>}
     */
    private function filtering(string $playerId, MyDataCriteria $criteria): array
    {
        $now = $this->clock->now();
        $conditions = [];
        $parameters = [
            'playerId' => $playerId,
            'now' => $now->format('Y-m-d H:i:s'),
        ];

        $search = PuzzleTextSearch::fromUserInput($criteria->search);

        if ($criteria->search !== null && $search->isEmpty() === false) {
            // The catalogue's own search rule for the puzzle's names and codes, or the brand's name holds the text
            $conditions[] = '(' . $search->condition('p') . ' OR m.name ILIKE :brandContains)';
            $parameters = [...$parameters, ...$search->parameters($now)];
            $parameters['brandContains'] = '%' . addcslashes($criteria->search, '%_\\') . '%';
        }

        if ($criteria->pieces?->minPieces !== null) {
            $conditions[] = 'p.pieces_count >= :minPieces';
            $parameters['minPieces'] = $criteria->pieces->minPieces;
        }

        if ($criteria->pieces?->maxPieces !== null) {
            $conditions[] = 'p.pieces_count <= :maxPieces';
            $parameters['maxPieces'] = $criteria->pieces->maxPieces;
        }

        if ($criteria->solvingType !== null) {
            $conditions[] = 'pst.puzzling_type = :solvingType';
            $parameters['solvingType'] = $criteria->solvingType;
        }

        if ($criteria->year !== null) {
            $conditions[] = 'COALESCE(pst.finished_at, pst.tracked_at) >= :yearStart AND COALESCE(pst.finished_at, pst.tracked_at) < :yearEnd';
            $parameters['yearStart'] = sprintf('%04d-01-01 00:00:00', $criteria->year);
            $parameters['yearEnd'] = sprintf('%04d-01-01 00:00:00', $criteria->year + 1);
        }

        if ($criteria->firstTryOnly) {
            $conditions[] = 'pst.first_attempt = true';
        }

        if ($criteria->importedOnly) {
            $conditions[] = self::FROM_A_FILE;
        }

        if ($criteria->withComment) {
            $conditions[] = "pst.comment IS NOT NULL AND btrim(pst.comment) <> ''";
        }

        if ($criteria->withPhoto) {
            $conditions[] = 'pst.finished_puzzle_photo IS NOT NULL';
        }

        return [$conditions, $parameters];
    }

    /**
     * @return MyDataPage<MyDataResultRow>
     */
    private function fetch(string $playerId, MyDataCriteria $criteria, null|OwnFieldFilterSql $ownFields): MyDataPage
    {
        [$conditions, $parameters] = $this->filtering($playerId, $criteria);
        $types = [];
        $ownJoin = '';

        if ($ownFields !== null && $ownFields->isUsed()) {
            $ownJoin = $ownFields->join;
            $conditions = [...$conditions, ...$ownFields->where()];
            $parameters = [...$parameters, ...$ownFields->parameters];
            $types = $ownFields->types;
        }

        $where = $conditions === [] ? '' : 'WHERE ' . implode("\n    AND ", $conditions);
        $direction = $criteria->descending ? 'DESC' : 'ASC';

        // Every order ends on the result's id: equal values never straddle two pages
        $ownOrder = $ownFields?->orderBy;
        $orderBy = $ownOrder !== null && $ownJoin !== ''
            ? "{$ownOrder} {$direction} NULLS LAST, CAST(COALESCE(pst.finished_at, pst.tracked_at) AS DATE) DESC, pst.tracked_at DESC, pst.id DESC"
            : match ($criteria->sort) {
                MyDataSort::Time => "pst.seconds_to_solve {$direction} NULLS LAST, pst.id",
                MyDataSort::Pieces => "p.pieces_count {$direction}, p.name, pst.id",
                MyDataSort::Name => "p.name {$direction}, pst.id",
                MyDataSort::Brand => "m.name {$direction} NULLS LAST, p.name, pst.id",
                default => "COALESCE(pst.finished_at, pst.tracked_at) {$direction}, pst.tracked_at {$direction}, pst.id",
            };

        $mine = self::MINE;
        $source = self::SOURCE;
        $puzzleColumns = ExportablePuzzle::SQL_COLUMNS;
        // A teammate with a private profile is shown as on the player's own profile results: not by name, unless
        // they let this player see them (the allow list). Their name never leaves the database then
        $otherIsPrivate = $this->privateProfileAccess->sqlIsPrivate('other');
        $limit = MyDataCriteria::PAGE_SIZE;
        $offset = $criteria->offset();

        $query = <<<SQL
WITH {$mine}
SELECT
    pst.id AS time_id,
    pst.seconds_to_solve,
    pst.pieces_placed,
    pst.time_limit_seconds,
    pst.finished_at,
    pst.finished_at_precision,
    pst.tracked_at,
    pst.first_attempt,
    pst.finished_puzzle_photo IS NOT NULL AS has_photo,
    pst.comment,
    pst.puzzling_type,
    pst.puzzlers_count,
    {$source} AS created_via,
    pst.suspicious,
    -- Nobody else registered is on it: the player tracked it, alone or with guests (cells are edited in place only then)
    (pst.player_id = :playerId AND NOT EXISTS (
        SELECT 1
        FROM json_array_elements(pst.team -> 'puzzlers') AS member(player)
        WHERE (member.player ->> 'player_id') IS NOT NULL
            AND (member.player ->> 'player_id') IS DISTINCT FROM :playerId
    )) AS only_registered_member,
    (
        SELECT json_agg(
            json_build_object(
                'hidden', COALESCE({$otherIsPrivate}, false),
                'name', CASE WHEN COALESCE({$otherIsPrivate}, false) THEN NULL ELSE COALESCE(
                    other.name,
                    player_elem.player ->> 'player_name',
                    CASE WHEN other.code IS NOT NULL THEN '#' || UPPER(other.code) ELSE NULL END
                ) END
            )
            ORDER BY player_elem.ordinality
        )
        FROM json_array_elements(pst.team -> 'puzzlers') WITH ORDINALITY AS player_elem(player, ordinality)
        LEFT JOIN player other ON other.id = (player_elem.player ->> 'player_id')::UUID
        WHERE (player_elem.player ->> 'player_id') IS DISTINCT FROM :playerId
            AND COALESCE(other.name, player_elem.player ->> 'player_name', other.code) IS NOT NULL
    ) AS co_puzzlers,
    (SELECT puzzling_team.name FROM puzzling_team WHERE puzzling_team.id = pst.puzzling_team_id) AS team_name,
    -- "Link my results" to an event not public yet (creation-wizard.md "Backfill"): the event the link waits for - every
    -- row here is the player's own and changeable by them (an imported event result never gets a waiting link)
    (
        SELECT COALESCE(waiting_competition.name, waiting_series.name)
        FROM waiting_event_link waiting
            LEFT JOIN competition waiting_competition ON waiting_competition.id = waiting.competition_id
            LEFT JOIN competition_series waiting_series ON waiting_series.id = waiting.series_id
        WHERE waiting.puzzle_solving_time_id = pst.id
    ) AS waiting_event_name,
    {$puzzleColumns},
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    COUNT(*) OVER () AS total
FROM mine
INNER JOIN puzzle_solving_time pst ON pst.id = mine.id
INNER JOIN puzzle p ON p.id = pst.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
{$ownJoin}
{$where}
ORDER BY {$orderBy}
LIMIT {$limit} OFFSET {$offset}
SQL;

        $rows = $this->database->executeQuery($query, $parameters, $types)->fetchAllAssociative();

        $results = [];
        $total = 0;

        foreach ($rows as $row) {
            $puzzle = ExportablePuzzle::fromDatabaseRow($row, $this->uploadedAssetsBaseUrl);

            if ($puzzle === null) {
                continue;
            }

            /** @var int|string $rowTotal */
            $rowTotal = $row['total'];
            $total = (int) $rowTotal;
            $results[] = MyDataResultRow::fromDatabaseRow($row, $puzzle);
        }

        return new MyDataPage($results, $total, $criteria->page);
    }
}
