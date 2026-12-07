<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nette\Utils\Json;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\SharedResultPhoto;
use SpeedPuzzling\Web\Results\SharedResultPhotosSummary;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\ResultPhotoPaths;

/**
 * The photo rows ("Photos from players" on the puzzle page, "Photos" on a profile) and their "See all" grids
 * (docs/features/result-photos.md "As built: phase 3"): every photo of the results shown to others, newest result
 * first, each result's cover first, then its photos 2-5.
 *
 * A result is listed when its photos are shown to others for this viewer (ResultPhotosVisibility::sqlShownToOthers():
 * switched on, not imported, the puzzle not hidden, nobody of it masked) and:
 * - it needs no verification (`suspicious` - its photos stay on the result itself, never in a row);
 * - nobody of it is hidden from the viewer (HiddenPlayers: the tracker, and a pair/team with a hidden member).
 * The rows show photos shown to others only - also to whoever may edit a result (a private photo of their own is not
 * "from players"); they see theirs on the result itself. Only stored paths come back - the page shows stripped
 * imgproxy renditions of them.
 *
 * Each list has a summary (how many photos, and a stamp of exactly what is listed: any change - a photo added, removed
 * or reordered, a switch turned off, a player gone private or blocked - is another stamp, so the strip's frame URL
 * changes with it) and its rows (a page of the list).
 */
readonly final class GetSharedResultPhotos
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private ResultPhotosVisibility $resultPhotosVisibility,
        private ClockInterface $clock,
    ) {
    }

    public function summaryOfPuzzle(string $puzzleId): SharedResultPhotosSummary
    {
        if (Uuid::isValid($puzzleId) === false) {
            return SharedResultPhotosSummary::none();
        }

        return $this->summary($this->puzzleResults(), ['puzzleId' => $puzzleId]);
    }

    /**
     * @return list<SharedResultPhoto>
     */
    public function ofPuzzle(string $puzzleId, int $limit, int $offset = 0): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            return [];
        }

        return $this->photos($this->puzzleResults(), ['puzzleId' => $puzzleId], $limit, $offset);
    }

    public function summaryOfPlayer(string $playerId): SharedResultPhotosSummary
    {
        if (Uuid::isValid($playerId) === false) {
            return SharedResultPhotosSummary::none();
        }

        return $this->summary($this->playerResults(), self::playerParameters($playerId));
    }

    /**
     * @return list<SharedResultPhoto>
     */
    public function ofPlayer(string $playerId, int $limit, int $offset = 0): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        return $this->photos($this->playerResults(), self::playerParameters($playerId), $limit, $offset);
    }

    /**
     * The results of one puzzle whose photos are listed - driven by the puzzle's results (its foreign key index), only
     * those with a cover are asked anything more
     */
    private function puzzleResults(): string
    {
        return <<<SQL
SELECT pst.id
FROM puzzle_solving_time pst
WHERE pst.puzzle_id = :puzzleId
    AND pst.finished_puzzle_photo IS NOT NULL
SQL;
    }

    /**
     * The results one player took part in: tracked by them (custom_pst_player_tracked_at) or a pair/team they are a
     * member of (custom_pst_team_puzzlers_gin - only its containment form uses it, docs/database-indexes.md)
     */
    private function playerResults(): string
    {
        return <<<SQL
SELECT pst.id
FROM puzzle_solving_time pst
WHERE pst.player_id = :playerId
    AND pst.finished_puzzle_photo IS NOT NULL
UNION
SELECT pst.id
FROM puzzle_solving_time pst
WHERE pst.team IS NOT NULL
    AND (pst.team::jsonb -> 'puzzlers') @> CAST(:member AS jsonb)
    AND pst.finished_puzzle_photo IS NOT NULL
SQL;
    }

    /**
     * @return array{playerId: string, member: string}
     */
    private static function playerParameters(string $playerId): array
    {
        return [
            'playerId' => $playerId,
            'member' => Json::encode([['player_id' => strtolower($playerId)]]),
        ];
    }

    /**
     * Every listed photo, one row each, in the list's order: `shown` = the listed results, `photo` = their photos
     */
    private function listedPhotos(string $candidates): string
    {
        $shown = $this->resultPhotosVisibility->sqlShownToOthers('pst', 'puzzle');
        $notHidden = $this->hiddenPlayers->sqlExclude('pst.player_id') . $this->hiddenPlayers->sqlExcludeTeam('pst.team');
        $extraPhotos = ResultPhotoPaths::sqlColumn('pst');

        return <<<SQL
WITH candidate AS (
    {$candidates}
),
shown AS MATERIALIZED (
    SELECT
        pst.id,
        pst.player_id,
        pst.puzzle_id,
        pst.finished_puzzle_photo,
        {$extraPhotos},
        COALESCE(pst.finished_at, pst.tracked_at) AS solved_at,
        CASE WHEN pst.finished_at IS NOT NULL THEN pst.finished_at_precision END AS solved_at_precision,
        pst.tracked_at
    FROM candidate
    JOIN puzzle_solving_time pst ON pst.id = candidate.id
    JOIN puzzle ON puzzle.id = pst.puzzle_id
    WHERE pst.suspicious = false
        AND pst.player_id IS NOT NULL
        AND {$shown}
        {$notHidden}
),
photo AS (
    SELECT shown.*, listed.path, listed.position
    FROM shown
    CROSS JOIN LATERAL (
        SELECT shown.finished_puzzle_photo AS path, 1 AS position
        UNION ALL
        SELECT rp.path, rp.position FROM result_photo rp WHERE rp.puzzle_solving_time_id = shown.id
    ) listed
)
SQL;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function summary(string $candidates, array $parameters): SharedResultPhotosSummary
    {
        $query = $this->listedPhotos($candidates) . <<<SQL
SELECT
    COUNT(*) AS photos_count,
    md5(COALESCE(string_agg(photo.id::text || ' ' || photo.path, '|' ORDER BY photo.solved_at DESC, photo.tracked_at DESC, photo.id DESC, photo.position), '')) AS version
FROM photo
SQL;

        /** @var array{photos_count: int|string, version: string} $row */
        $row = $this->database->fetchAssociative($query, [
            ...$parameters,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        $count = (int) $row['photos_count'];

        return new SharedResultPhotosSummary($count, $count > 0 ? substr($row['version'], 0, 12) : '');
    }

    /**
     * @param array<string, string> $parameters
     * @return list<SharedResultPhoto>
     */
    private function photos(string $candidates, array $parameters, int $limit, int $offset): array
    {
        $query = $this->listedPhotos($candidates) . <<<SQL
SELECT
    photo.id AS time_id,
    photo.path,
    photo.position,
    photo.finished_puzzle_photo,
    photo.extra_photos,
    photo.solved_at,
    photo.solved_at_precision,
    tracker.id AS player_id,
    tracker.name AS player_name,
    tracker.code AS player_code,
    tracker.avatar AS player_avatar,
    tracker.country AS player_country,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name
FROM photo
JOIN player tracker ON tracker.id = photo.player_id
JOIN puzzle ON puzzle.id = photo.puzzle_id
ORDER BY photo.solved_at DESC, photo.tracked_at DESC, photo.id DESC, photo.position
LIMIT :limit OFFSET :offset
SQL;

        $rows = $this->database->fetchAllAssociative($query, [
            ...$parameters,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => max(1, $limit),
            'offset' => max(0, $offset),
        ], [
            'limit' => ParameterType::INTEGER,
            'offset' => ParameterType::INTEGER,
        ]);

        return array_map(static function (array $row): SharedResultPhoto {
            /**
             * @var array{
             *     time_id: string,
             *     path: string,
             *     position: int|string,
             *     finished_puzzle_photo: string,
             *     extra_photos: null|string,
             *     solved_at: string,
             *     solved_at_precision: null|string,
             *     player_id: string,
             *     player_name: null|string,
             *     player_code: string,
             *     player_avatar: null|string,
             *     player_country: null|string,
             *     puzzle_id: string,
             *     puzzle_name: string,
             * } $row
             */

            return new SharedResultPhoto(
                timeId: $row['time_id'],
                path: $row['path'],
                position: (int) $row['position'],
                resultPhotos: [$row['finished_puzzle_photo'], ...ResultPhotoPaths::fromJson($row['extra_photos'])],
                playerId: $row['player_id'],
                playerName: $row['player_name'],
                playerCode: strtoupper($row['player_code']),
                playerAvatar: $row['player_avatar'],
                playerCountry: CountryCode::fromCode($row['player_country']),
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                solvedAt: new DateTimeImmutable($row['solved_at']),
                solvedAtPrecision: DatePrecision::ofStored($row['solved_at_precision']),
            );
        }, $rows);
    }
}
