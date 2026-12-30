<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nette\Utils\Json;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\GalleryCardFacts;
use SpeedPuzzling\Web\Results\GalleryView;
use SpeedPuzzling\Web\Results\SharedResultPhoto;
use SpeedPuzzling\Web\Results\SharedResultPhotosStrip;
use SpeedPuzzling\Web\Results\SharedResultPhotosSummary;
use SpeedPuzzling\Web\Services\Card\PhotoCollageCard;
use SpeedPuzzling\Web\Services\Gallery\GalleryPhotoSources;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\ResultPhotos\ProfileHiddenResultPhotosRule;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\GalleryResolvedBy;
use SpeedPuzzling\Web\Value\PuzzleCardLines;
use SpeedPuzzling\Web\Value\ResultPhotoPaths;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * The "See all" photo grids of a puzzle ("Photos from players") and of a player ("Photos") and the count on the links
 * to them (docs/features/result-photos.md "As built: phase 3"): every photo of the results shown to others, newest
 * result first, each result's cover first, then its photos 2-5.
 *
 * A result is listed when its photos are shown to others for this viewer (ResultPhotosVisibility::sqlShownToOthers():
 * switched on, not imported, the puzzle not hidden, nobody of it masked) and:
 * - it needs no verification (`suspicious` - its photos stay on the result itself, never in a grid);
 * - nobody of it is hidden from the viewer (HiddenPlayers: the tracker, and a pair/team with a hidden member).
 * The grids show photos shown to others only - also to whoever may edit a result (a private photo of their own is not
 * "from players"); they see theirs on the result itself. Only stored paths come back - the page shows stripped
 * imgproxy renditions of them.
 *
 * Each list has a summary (how many photos) and its rows (a page of the list); a profile's photo row takes its first
 * photos and the count in one statement (stripOfPlayer()).
 *
 * The one photo read model of galleries too (docs/features/galleries.md §2.1, §5.1): every list runs through the same
 * listedPhotos(), parameterised by its candidates, its visibility fragment and its order, so the grids, the galleries
 * and an event's Community tab cannot drift apart:
 * - a gallery (ofGallery()): its source's candidates (GalleryPhotoSource - an album's items, the photo wall's results)
 *   under ResultPhotosVisibility::sqlShownInOwnersGallery() - the owner's own privacy was the gallery's gate
 *   (GalleryAccess); the owner gets exactly what a guest with the link gets (sqlShownInOwnersGalleryToEveryone(), no
 *   HiddenPlayers of theirs);
 * - an event's Community finishes (communityOfCompetition()): the event's results while it is publicly visible, minus
 *   the puzzles a round of the event still keeps back and the finishes its team hid.
 */
readonly final class GetSharedResultPhotos
{
    /** Newest result first, each result's cover first - the grids', the photo wall's and the Community tab's order */
    private const string NEWEST_FIRST = 'photo.solved_at DESC, photo.tracked_at DESC, photo.id DESC, photo.position';

    /** A player's lists carry whether the player hid the result from their profile (playerListing()) */
    private const string HIDDEN_FROM_PROFILE = ",\n    photo.hidden_from_profile";

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private ResultPhotosVisibility $resultPhotosVisibility,
        private ClockInterface $clock,
        private GalleryPhotoSources $galleryPhotoSources,
    ) {
    }

    public function summaryOfPuzzle(string $puzzleId): SharedResultPhotosSummary
    {
        if (Uuid::isValid($puzzleId) === false) {
            return SharedResultPhotosSummary::none();
        }

        return $this->summary($this->listedPhotos($this->puzzleResults()), ['puzzleId' => $puzzleId]);
    }

    /**
     * @return list<SharedResultPhoto>
     */
    public function ofPuzzle(string $puzzleId, int $limit, int $offset = 0): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            return [];
        }

        return $this->photos($this->listedPhotos($this->puzzleResults()), ['puzzleId' => $puzzleId], $limit, $offset)[0];
    }

    public function summaryOfPlayer(string $playerId): SharedResultPhotosSummary
    {
        if (Uuid::isValid($playerId) === false) {
            return SharedResultPhotosSummary::none();
        }

        return $this->summary($this->playerListing(), self::playerParameters($playerId));
    }

    /**
     * @param null|string $viewerId who looks, for the cards of the puzzles
     *
     * @return list<SharedResultPhoto>
     */
    public function ofPlayer(string $playerId, int $limit, int $offset = 0, null|string $viewerId = null): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        return $this->photos($this->playerListing(), self::playerParameters($playerId), $limit, $offset, select: self::HIDDEN_FROM_PROFILE, viewerId: $viewerId)[0];
    }

    /**
     * The profile's photo row: its first photos and how many there are, one statement (the count is the list's, taken
     * before the limit) - the profile spends no more than the summary alone would
     */
    public function stripOfPlayer(string $playerId, int $limit): SharedResultPhotosStrip
    {
        if (Uuid::isValid($playerId) === false) {
            return SharedResultPhotosStrip::none();
        }

        [$photos, $count] = $this->photos($this->playerListing(), self::playerParameters($playerId), $limit, 0, select: self::HIDDEN_FROM_PROFILE);

        return new SharedResultPhotosStrip($photos, $count);
    }

    /**
     * How many photos of a gallery this viewer is shown - the private owner's warning names it ("these N photos")
     */
    public function summaryOfGallery(GalleryView $gallery, GalleryResolvedBy $resolvedBy): SharedResultPhotosSummary
    {
        [$listed, $parameters] = $this->galleryListing($gallery, $resolvedBy);

        return $this->summary($listed, $parameters);
    }

    /**
     * A page of a gallery's photos for the viewer its GalleryView was read for - whether they may see the gallery at all
     * is GalleryAccess's question, asked before. The owner gets exactly what a guest with the link gets (the token page),
     * and so does a viewer who reached it by id (an admin on a report);
     * the owner's page of every item with the reason one is not shown (`my_gallery`, by id) comes with G2.
     *
     * @return list<SharedResultPhoto>
     */
    public function ofGallery(GalleryView $gallery, GalleryResolvedBy $resolvedBy, int $limit, int $offset = 0): array
    {
        [$listed, $parameters, $order] = $this->galleryListing($gallery, $resolvedBy);

        return $this->photos($listed, $parameters, $limit, $offset, $order)[0];
    }

    /**
     * A page of a gallery's photos and how many the viewer is shown in all - one statement (the gallery page, its pager).
     * The same list as ofGallery().
     *
     * @param null|string $viewerId who looks, for the cards of the puzzles - what is listed never depends on it
     */
    public function pageOfGallery(GalleryView $gallery, GalleryResolvedBy $resolvedBy, int $limit, int $offset = 0, null|string $viewerId = null): SharedResultPhotosStrip
    {
        [$listed, $parameters, $order] = $this->galleryListing($gallery, $resolvedBy);
        [$photos, $count] = $this->photos($listed, $parameters, $limit, $offset, $order, viewerId: $viewerId);

        return new SharedResultPhotosStrip($photos, $count);
    }

    /**
     * What a gallery's preview card shows (docs/features/galleries.md §5.3) - one statement, the same for everybody:
     * what a guest with the link is shown (sqlShownInOwnersGalleryToEveryone(), nobody's blocks), never what a viewer's
     * allow list adds. Up to PhotoCollageCard::MAX_PHOTOS photos - the covers of the gallery's results in its order (an
     * album's own cover first), then their other photos - and the counts: photos, puzzles (distinct), pieces (puzzled,
     * per finish: an unfinished result counts its pieces placed - CountsAsSolve::piecesPuzzled()).
     */
    public function cardFactsOfGallery(GalleryView $gallery): GalleryCardFacts
    {
        $source = $this->galleryPhotoSources->of($gallery->source);
        $piecesPuzzled = CountsAsSolve::piecesPuzzled('pst', 'COALESCE(pst.pieces_count_snapshot, puzzle.pieces_count)');
        $listed = $this->listedPhotos(
            $source->candidates(),
            shown: ResultPhotosVisibility::sqlShownInOwnersGalleryToEveryone('pst', 'puzzle', ':ownerId'),
            notHidden: '',
            columns: ",\n        candidate.item_sort,\n        {$piecesPuzzled} AS pieces_puzzled",
        );
        $order = $source->order();
        $maxPhotos = PhotoCollageCard::MAX_PHOTOS;

        $query = $listed . <<<SQL
SELECT
    (SELECT COUNT(*) FROM photo) AS photos,
    (SELECT COUNT(DISTINCT shown.puzzle_id) FROM shown) AS puzzles,
    (SELECT COALESCE(SUM(shown.pieces_puzzled), 0) FROM shown) AS pieces,
    (
        SELECT COALESCE(json_agg(card.path ORDER BY card.rank), '[]')
        FROM (
            SELECT photo.path, ROW_NUMBER() OVER (ORDER BY (photo.id = CAST(:coverId AS UUID)) IS TRUE DESC, photo.position > 1, {$order}) AS rank
            FROM photo
        ) card
        WHERE card.rank <= {$maxPhotos}
    ) AS paths
SQL;

        /** @var array{photos: int|string, puzzles: int|string, pieces: int|string, paths: string} $row */
        $row = $this->database->fetchAssociative($query, [
            'ownerId' => strtolower($gallery->ownerId),
            ...$source->parameters($gallery),
            'coverId' => $gallery->coverSolvingTimeId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        /** @var list<string> $paths */
        $paths = Json::decode($row['paths'], forceArrays: true);

        return new GalleryCardFacts($gallery, $paths, (int) $row['photos'], (int) $row['puzzles'], (int) $row['pieces']);
    }

    /**
     * @param bool $withHidden the event team's view (docs/features/galleries.md §3.3): the finishes it hid from the event
     *        count too - every other rule stays
     */
    public function summaryOfCompetition(string $competitionId, bool $withHidden = false): SharedResultPhotosSummary
    {
        if (Uuid::isValid($competitionId) === false) {
            return SharedResultPhotosSummary::none();
        }

        return $this->summary($this->communityListing($withHidden), ['competitionId' => strtolower($competitionId)]);
    }

    /**
     * summaryOfCompetition()'s listing as SQL - a WITH chain whose last part `photo` holds the event's Community photos -
     * for a reader that counts or lists more beside it in the same statement (GetEventPhotos: the uploads). `$forEveryone`
     * = the card's view, for nobody in particular (ResultPhotosVisibility::sqlShownToEveryone(), nobody's blocks -
     * GetEventPhotos::cardFacts()). Bind :competitionId and :now.
     */
    public function communityOfCompetitionListing(bool $withHidden = false, bool $forEveryone = false): string
    {
        return $this->communityListing($withHidden, $forEveryone);
    }

    /**
     * The shared finish photos of an event - its Community tab (docs/features/galleries.md §3.3) - newest result first
     *
     * @param bool $withHidden the event team's view: the finishes it hid from the event are listed too, marked
     *        (SharedResultPhoto::$hiddenFromEvent) - every other rule stays (shown to others for this viewer, blocks,
     *        "needs verification", the round-picture rule, a publicly visible event)
     * @return list<SharedResultPhoto>
     */
    public function communityOfCompetition(string $competitionId, int $limit, int $offset = 0, bool $withHidden = false): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        return $this->photos(
            $this->communityListing($withHidden),
            ['competitionId' => strtolower($competitionId)],
            $limit,
            $offset,
            select: $withHidden ? ",\n    photo.hidden_from_event" : '',
        )[0];
    }

    /**
     * The results one player took part in: tracked by them (custom_pst_player_tracked_at) or a pair/team they are a
     * member of (custom_pst_team_puzzlers_gin - only its containment form uses it, docs/database-indexes.md). Bind
     * playerParameters(). Public for PhotoWallSource: the photo wall is exactly these results.
     *
     * `hidden_from_profile`: the player hid a pair/team result somebody else added from their profile - that one with
     * the eye, or all of them with "Show my partners' photos on my profile" off (docs/features/result-photos.md "Hide from my
     * profile") - the profile's lists keep it only for the people in the result (playerListing()), the photo wall never.
     */
    public static function sqlPlayerResults(): string
    {
        $hidden = ProfileHiddenResultPhotosRule::sqlHidden('pst');

        return <<<SQL
SELECT pst.id, false AS hidden_from_profile
FROM puzzle_solving_time pst
WHERE pst.player_id = :playerId
    AND pst.finished_puzzle_photo IS NOT NULL
UNION
SELECT pst.id, {$hidden} AS hidden_from_profile
FROM puzzle_solving_time pst
WHERE pst.team IS NOT NULL
    AND pst.player_id IS DISTINCT FROM CAST(:playerId AS UUID)
    AND (pst.team::jsonb -> 'puzzlers') @> CAST(:member AS jsonb)
    AND pst.finished_puzzle_photo IS NOT NULL
SQL;
    }

    /**
     * @return array{playerId: string, member: string}
     */
    public static function playerParameters(string $playerId): array
    {
        return [
            'playerId' => $playerId,
            'member' => Json::encode([['player_id' => strtolower($playerId)]]),
        ];
    }

    /**
     * A player's photos (their profile's row, its "See all" grid): the results they took part in, minus those they hid
     * from their profile - which stay, marked, for the people in the result (docs/features/result-photos.md "Hide from my
     * profile": the member sees what they hid, and so do the others in it)
     */
    private function playerListing(): string
    {
        $peopleOfTheResult = $this->resultPhotosVisibility->sqlEditableByViewer('pst');

        return $this->listedPhotos(
            self::sqlPlayerResults(),
            where: "\n        AND (candidate.hidden_from_profile = false OR {$peopleOfTheResult})",
            columns: ",\n        candidate.hidden_from_profile",
        );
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
     * @return array{string, array<string, string>, string} the listing, its parameters and its order
     */
    private function galleryListing(GalleryView $gallery, GalleryResolvedBy $resolvedBy): array
    {
        $source = $this->galleryPhotoSources->of($gallery->source);
        // The owner's view is a guest's with the link, whichever way it was reached (G0): nothing that depends on who
        // looks, nobody hidden by the owner's own blocks
        $ownersView = $gallery->isOwnersView();
        // Reached by id (an admin on a report, 3.2) = what the gallery shows to everybody, never what this viewer's own
        // allow lists add; the viewer's blocks still apply to anyone but the owner
        $everybodysView = $ownersView || $resolvedBy === GalleryResolvedBy::Id;

        $listed = $this->listedPhotos(
            $source->candidates(),
            shown: $everybodysView
                ? ResultPhotosVisibility::sqlShownInOwnersGalleryToEveryone('pst', 'puzzle', ':ownerId')
                : $this->resultPhotosVisibility->sqlShownInOwnersGallery('pst', 'puzzle', ':ownerId'),
            notHidden: $ownersView ? '' : null,
            columns: ",\n        candidate.item_sort",
        );

        return [
            $listed,
            ['ownerId' => strtolower($gallery->ownerId), ...$source->parameters($gallery)],
            $source->order(),
        ];
    }

    /**
     * A row of the photo columns the lists select (photos(); GetEventPhotos::community() for an event's finishes)
     *
     * @param array<string, mixed> $row
     */
    public static function photoFromRow(array $row): SharedResultPhoto
    {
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
         *     hidden_from_event?: bool,
         *     hidden_from_profile?: bool,
         *     pieces_count?: int|string,
         *     brand_name?: null|string,
         *     card_lines?: null|string,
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
            hiddenFromEvent: ($row['hidden_from_event'] ?? false) === true,
            hiddenFromProfile: ($row['hidden_from_profile'] ?? false) === true,
            piecesCount: isset($row['pieces_count']) ? (int) $row['pieces_count'] : null,
            brandName: $row['brand_name'] ?? null,
            cardLines: PuzzleCardLines::ofListed($row['card_lines'] ?? null),
        );
    }

    /**
     * An event's results with a cover, while the event is publicly visible: not those its team hid from Community, not
     * those of a puzzle a round of the event still keeps back (secret before the reveal, unboxed before the first publish
     * - RoundPuzzleReveal). Series-level picks (no competition_id) are no edition's. Bind :competitionId.
     */
    private function communityListing(bool $withHidden = false, bool $forEveryone = false): string
    {
        $publiclyVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $hiddenFromEvent = <<<SQL
EXISTS (
        SELECT 1 FROM event_hidden_result
        WHERE event_hidden_result.competition_id = pst.competition_id
            AND event_hidden_result.puzzle_solving_time_id = pst.id
    )
SQL;
        // The team's view lists a hidden finish, marked; everybody else never gets one
        $selected = $withHidden ? "pst.id, {$hiddenFromEvent} AS hidden_from_event" : 'pst.id';
        $notHiddenFromEvent = $withHidden ? '' : "\n    AND NOT {$hiddenFromEvent}";
        $candidates = <<<SQL
SELECT {$selected}
FROM puzzle_solving_time pst
WHERE pst.competition_id = :competitionId
    AND pst.finished_puzzle_photo IS NOT NULL{$notHiddenFromEvent}
    AND EXISTS (
        SELECT 1
        FROM competition c
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE c.id = :competitionId
            AND {$publiclyVisible}
    )
SQL;

        return $this->listedPhotos(
            $candidates,
            shown: $forEveryone ? ResultPhotosVisibility::sqlShownToEveryone('pst', 'puzzle') : null,
            notHidden: $forEveryone ? '' : null,
            joins: "\n    " . RoundPuzzleReveal::sqlCompetitionKeepsPictureJoin('puzzle', 'CAST(:competitionId AS UUID)', 'event_picture'),
            where: "\n        AND event_picture.kept IS NOT TRUE",
            columns: $withHidden ? ",\n        candidate.hidden_from_event" : '',
        );
    }

    /**
     * Every listed photo, one row each, in the list's order: `shown` = the listed results, `photo` = their photos.
     * By default (the grids) a result is shown when ResultPhotosVisibility::sqlShownToOthers() says so and nobody of it
     * is hidden from the viewer (HiddenPlayers); a gallery passes its own fragment, the owner's view no HiddenPlayers.
     * `$joins` / `$where` narrow `shown` further (puzzle_solving_time `pst`, puzzle `puzzle`), `$columns` carries
     * candidate columns through (`candidate.item_sort`).
     */
    private function listedPhotos(
        string $candidates,
        null|string $shown = null,
        null|string $notHidden = null,
        string $joins = '',
        string $where = '',
        string $columns = '',
    ): string {
        $shown ??= $this->resultPhotosVisibility->sqlShownToOthers('pst', 'puzzle');
        $notHidden ??= $this->hiddenPlayers->sqlExclude('pst.player_id') . $this->hiddenPlayers->sqlExcludeTeam('pst.team');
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
        pst.tracked_at{$columns}
    FROM candidate
    JOIN puzzle_solving_time pst ON pst.id = candidate.id
    JOIN puzzle ON puzzle.id = pst.puzzle_id{$joins}
    WHERE pst.suspicious = false
        AND pst.player_id IS NOT NULL
        AND {$shown}{$where}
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
    private function summary(string $listed, array $parameters): SharedResultPhotosSummary
    {
        $query = $listed . <<<SQL
SELECT COUNT(*) FROM photo
SQL;

        $count = $this->database->fetchOne($query, [
            ...$parameters,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);
        assert(is_int($count) || is_string($count));

        return new SharedResultPhotosSummary((int) $count);
    }

    /**
     * A page of the list and how many photos the whole list has (0 when the page is empty: past the end of the list)
     *
     * @param array<string, string> $parameters
     * @param null|string $viewerId whose times on the puzzles come along, in the same statement and only for the page's photos
     * @return array{list<SharedResultPhoto>, int}
     */
    private function photos(string $listed, array $parameters, int $limit, int $offset, string $order = self::NEWEST_FIRST, string $select = '', null|string $viewerId = null): array
    {
        if ($viewerId !== null) {
            $select .= ",\n    " . PuzzleCardLines::sqlListed('puzzle.id', ':cardViewerId') . ' AS card_lines';
            $parameters['cardViewerId'] = $viewerId;
        }

        $query = $listed . <<<SQL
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
    puzzle.name AS puzzle_name,
    puzzle.pieces_count,
    manufacturer.name AS brand_name,
    COUNT(*) OVER () AS total{$select}
FROM photo
JOIN player tracker ON tracker.id = photo.player_id
JOIN puzzle ON puzzle.id = photo.puzzle_id
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
ORDER BY {$order}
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

        $total = $rows === [] ? 0 : $rows[0]['total'];
        assert(is_int($total) || is_string($total));

        $photos = array_map(self::photoFromRow(...), $rows);

        return [$photos, (int) $total];
    }
}
