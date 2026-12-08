<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nette\Utils\Json;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\CommunityEventPhoto;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\EventPhotoForReport;
use SpeedPuzzling\Web\Results\EventPhotosCardFacts;
use SpeedPuzzling\Web\Results\EventPhotosSummary;
use SpeedPuzzling\Web\Results\OfficialEventPhoto;
use SpeedPuzzling\Web\Results\SharedResultPhoto;
use SpeedPuzzling\Web\Services\Card\PhotoCollageCard;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosHold;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EventPhotoKind;

/**
 * An event's photos (docs/features/galleries.md §5.1): its Photos page's tabs and its preview card.
 * - Community: the shared finish photos of the event's results (GetSharedResultPhotos::communityOfCompetition() - shown
 *   to others for this viewer, minus the players they blocked (HiddenPlayers), never "needs verification", a publicly
 *   visible event, minus the puzzles a round of the event still keeps back and the finishes its team hid) and, from E3,
 *   the photos players uploaded (`event_photo` rows of kind `community`, sqlUploads()), newest first together.
 * - Official (E2): the team's uploads, `event_photo` rows of kind `official`, in the team's order - credited to nobody,
 *   and for anybody but the team never one held for a reveal (EventPhotosHold).
 *
 * `$team` = the event's team (CompetitionEditVoter::COMPETITION_EDIT): the finishes it hid are listed too, marked; every
 * official photo, a held one marked; every Community upload (manage mode, §3.3): hidden and held ones marked, also those
 * of a player in a block relation with the viewer - credited "A puzzler" then.
 *
 * `$viewerId` = the signed-in viewer (null for a guest): a Community upload is theirs (seen also while hidden or held,
 * with no mark of the hold - D16), and a block either way between them and its uploader leaves it out (manage mode:
 * masks it). The block is read from `user_block` here, both ways, for the id given - not from HiddenPlayers, which
 * holds only the blocker's side and nothing without a request (a handler's check, seenBy()).
 */
readonly final class GetEventPhotos
{
    public function __construct(
        private GetSharedResultPhotos $getSharedResultPhotos,
        private Connection $database,
        private ClockInterface $clock,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * One statement - the team two (how many photos it hid, so its counts say what others see): the Community photos and,
     * beside them, the Official ones (EventPhotosSummary). For anybody but the team Official counts only what everybody
     * sees - a photo held for a reveal (EventPhotosHold) is in no count, no tab and no card of theirs.
     */
    public function summary(string $competitionId, bool $team, null|string $viewerId = null): EventPhotosSummary
    {
        if (Uuid::isValid($competitionId) === false) {
            return new EventPhotosSummary(official: 0, community: 0);
        }

        $official = self::sqlOfficial();
        $uploads = self::sqlUploads($team, $viewerId);
        $maxCovers = PhotoCollageCard::MAX_PHOTOS;
        $viewerCount = $team ? 'COUNT(*)' : 'COUNT(*) FILTER (WHERE official.for_everybody)';
        $query = $this->getSharedResultPhotos->communityOfCompetitionListing($team) . <<<SQL
,
official AS (
    {$official}
),
upload AS (
    {$uploads}
)
SELECT
    (SELECT COUNT(*) FROM photo) AS community,
    (SELECT COUNT(*) FROM upload) AS uploads,
    (SELECT COUNT(*) FILTER (WHERE upload.hidden) FROM upload) AS hidden_uploads,
    (SELECT COUNT(*) FILTER (WHERE upload.held_now) FROM upload) AS held_uploads,
    (SELECT {$viewerCount} FROM official) AS official,
    (SELECT COUNT(*) FILTER (WHERE official.held_now) FROM official) AS held_official,
    (SELECT COUNT(*) FILTER (WHERE official.for_everybody) FROM official) AS official_for_everybody,
    ARRAY_TO_JSON(ARRAY(
        SELECT official.path FROM official
        WHERE official.for_everybody
        ORDER BY official.sort NULLS LAST, official.created_at, official.id
        LIMIT {$maxCovers}
    )) AS official_covers
SQL;

        /** @var array{community: int|string, uploads: int|string, hidden_uploads: int|string, held_uploads: int|string, official: int|string, held_official: int|string, official_for_everybody: int|string, official_covers: string} $row */
        $row = $this->database->fetchAssociative($query, [
            'competitionId' => strtolower($competitionId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        $finishes = (int) $row['community'];
        $shownFinishes = $team ? $this->getSharedResultPhotos->summaryOfCompetition($competitionId)->count : $finishes;
        /** @var list<string> $covers */
        $covers = Json::decode($row['official_covers'], forceArrays: true);

        return new EventPhotosSummary(
            official: (int) $row['official'],
            community: $finishes + (int) $row['uploads'],
            // The uploader's own hidden photo is in their count, marked on its tile - only the team's counts subtract
            hiddenCommunity: $team ? max(0, $finishes - $shownFinishes) + (int) $row['hidden_uploads'] : 0,
            heldOfficial: $team ? (int) $row['held_official'] : 0,
            heldCommunity: $team ? (int) $row['held_uploads'] : 0,
            officialForEverybody: (int) $row['official_for_everybody'],
            officialCovers: $covers,
        );
    }

    /**
     * A page of the Official tab in the team's order. Anybody but the team: only what everybody sees, of a publicly
     * visible event. The team: every official photo (also of its draft - a preview), a held one marked. One statement.
     *
     * @return list<OfficialEventPhoto>
     */
    public function official(string $competitionId, bool $team, int $limit, int $offset): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        $official = self::sqlOfficial();
        $where = $team ? '' : "\nWHERE official.for_everybody";

        /** @var list<array{id: string, path: string, held_now: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH official AS (
    {$official}
)
SELECT official.id, official.path, official.held_now
FROM official{$where}
ORDER BY official.sort NULLS LAST, official.created_at, official.id
LIMIT :limit OFFSET :offset
SQL, [
            'competitionId' => strtolower($competitionId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => max(1, $limit),
            'offset' => max(0, $offset),
        ], [
            'limit' => ParameterType::INTEGER,
            'offset' => ParameterType::INTEGER,
        ]);

        return array_map(
            static fn (array $row): OfficialEventPhoto => new OfficialEventPhoto($row['id'], $row['path'], $team && $row['held_now']),
            $rows,
        );
    }

    /**
     * Every official photo of :competitionId with `held_now` (held for a reveal that still holds - EventPhotosHold) and
     * `for_everybody` (a publicly visible event, shown to everybody - EventPhotosHold::sqlShownToEverybody()). Bind :now.
     */
    private static function sqlOfficial(): string
    {
        $publiclyVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $holdIsOn = EventPhotosHold::sqlIsOn('CAST(:competitionId AS UUID)');
        $officialKind = EventPhotoKind::Official->value;

        return <<<SQL
SELECT
        ep.id,
        ep.path,
        ep.sort,
        ep.created_at,
        (ep.held_for_reveal AND hold.is_on) AS held_now,
        ({$publiclyVisible} AND NOT (ep.held_for_reveal AND hold.is_on)) AS for_everybody
    FROM event_photo ep
    JOIN competition c ON c.id = ep.competition_id
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    CROSS JOIN (SELECT {$holdIsOn} AS is_on) hold
    WHERE ep.competition_id = CAST(:competitionId AS UUID)
        AND ep.kind = '{$officialKind}'
        AND ep.hidden_at IS NULL
        AND ep.removed_by_uploader_at IS NULL
SQL;
    }

    /**
     * A page of the Community tab, newest first: the shared finishes (a photo each, its result's cover first) and the
     * uploads together - a finish by when it was solved, an upload by when it was uploaded. One statement.
     *
     * @return list<SharedResultPhoto|CommunityEventPhoto>
     */
    public function community(string $competitionId, bool $team, int $limit, int $offset, null|string $viewerId = null): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        $uploads = self::sqlUploads($team, $viewerId);
        $masked = "(NOT upload.mine AND ({$this->privateProfileAccess->sqlIsPrivate('uploader')} OR upload.blocked))";
        $hiddenFromEvent = $team ? 'photo.hidden_from_event' : 'false';
        $query = $this->getSharedResultPhotos->communityOfCompetitionListing($team) . <<<SQL
,
upload AS (
    {$uploads}
)
SELECT * FROM (
    SELECT
        'finish' AS item,
        photo.id AS time_id,
        photo.path,
        photo.position,
        photo.finished_puzzle_photo,
        photo.extra_photos,
        photo.solved_at,
        photo.solved_at_precision,
        photo.tracked_at AS listed_at,
        tracker.id AS player_id,
        tracker.name AS player_name,
        tracker.code AS player_code,
        tracker.avatar AS player_avatar,
        tracker.country AS player_country,
        puzzle.id AS puzzle_id,
        puzzle.name AS puzzle_name,
        {$hiddenFromEvent} AS hidden_from_event,
        false AS mine,
        false AS upload_hidden,
        false AS held,
        false AS blocked
    FROM photo
    JOIN player tracker ON tracker.id = photo.player_id
    JOIN puzzle ON puzzle.id = photo.puzzle_id

    UNION ALL

    SELECT
        'upload' AS item,
        upload.id AS time_id,
        upload.path,
        1 AS position,
        NULL AS finished_puzzle_photo,
        NULL::json AS extra_photos,
        upload.created_at AS solved_at,
        NULL AS solved_at_precision,
        upload.created_at AS listed_at,
        CASE WHEN {$masked} THEN NULL ELSE uploader.id END AS player_id,
        CASE WHEN {$masked} THEN NULL ELSE uploader.name END AS player_name,
        CASE WHEN {$masked} THEN NULL ELSE uploader.code END AS player_code,
        CASE WHEN {$masked} THEN NULL ELSE uploader.avatar END AS player_avatar,
        CASE WHEN {$masked} THEN NULL ELSE uploader.country END AS player_country,
        NULL::uuid AS puzzle_id,
        NULL AS puzzle_name,
        false AS hidden_from_event,
        upload.mine,
        upload.hidden AS upload_hidden,
        upload.held_now AND NOT upload.mine AS held,
        upload.blocked
    FROM upload
    JOIN player uploader ON uploader.id = upload.uploader_id
) item
ORDER BY item.solved_at DESC, item.listed_at DESC, item.time_id DESC, item.position
LIMIT :limit OFFSET :offset
SQL;

        $rows = $this->database->fetchAllAssociative($query, [
            'competitionId' => strtolower($competitionId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => max(1, $limit),
            'offset' => max(0, $offset),
        ], [
            'limit' => ParameterType::INTEGER,
            'offset' => ParameterType::INTEGER,
        ]);

        return array_map(static function (array $row) use ($team): SharedResultPhoto|CommunityEventPhoto {
            if ($row['item'] === 'finish') {
                return GetSharedResultPhotos::photoFromRow($row);
            }

            /**
             * @var array{
             *     time_id: string,
             *     path: string,
             *     solved_at: string,
             *     player_id: null|string,
             *     player_name: null|string,
             *     player_code: null|string,
             *     player_avatar: null|string,
             *     player_country: null|string,
             *     mine: bool,
             *     upload_hidden: bool,
             *     held: bool,
             *     blocked: bool,
             * } $row
             */

            return new CommunityEventPhoto(
                id: $row['time_id'],
                path: $row['path'],
                uploadedAt: new DateTimeImmutable($row['solved_at']),
                uploaderId: $row['player_id'],
                uploaderName: $row['player_id'] !== null ? $row['player_name'] : null,
                uploaderCode: $row['player_code'] !== null ? strtoupper($row['player_code']) : null,
                uploaderAvatar: $row['player_avatar'],
                uploaderCountry: CountryCode::fromCode($row['player_country']),
                mine: $row['mine'],
                // Only the team and the uploader ever get a hidden one
                hidden: $row['upload_hidden'],
                held: $team && $row['held'],
                blocked: $team && $row['blocked'],
            );
        }, $rows);
    }

    /**
     * An event photo the viewer may report, or block its uploader from (docs/features/galleries.md §4.3): one they see on
     * the event's Photos page as everybody does - the event publicly visible, not removed, not hidden, not held for a
     * reveal while the hold is on; a Community one not their own and with no block either way between them and its
     * uploader. Null for anything else - the same answer as an unknown id. One statement, the same rule as the page
     * (sqlUploads()) - read for the viewer whose id is given, so a handler asks it too.
     */
    public function seenBy(string $photoId, string $viewerId): null|EventPhotoForReport
    {
        if (Uuid::isValid($photoId) === false || Uuid::isValid($viewerId) === false) {
            return null;
        }

        $publiclyVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $shown = EventPhotosHold::sqlShownToEverybody('ep');
        $viewer = self::sqlViewer($viewerId);
        $blocked = self::sqlBlocked('ep.community_uploader_id', $viewer);

        /** @var false|array{id: string, competition_id: string, name: string, series_name: null|string, kind: string, path: string, uploader_id: null|string} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT ep.id, ep.competition_id, c.name, cs.name AS series_name, ep.kind, ep.path, ep.community_uploader_id AS uploader_id
FROM event_photo ep
JOIN competition c ON c.id = ep.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE ep.id = :photoId
    AND {$publiclyVisible}
    AND {$shown}
    AND (ep.community_uploader_id IS NULL OR (ep.community_uploader_id <> {$viewer} AND NOT {$blocked}))
SQL, [
            'photoId' => strtolower($photoId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        if ($row === false) {
            return null;
        }

        return new EventPhotoForReport(
            photoId: $row['id'],
            competitionId: $row['competition_id'],
            competitionName: (new CompetitionReference(name: $row['name'], slug: null, seriesName: $row['series_name']))->displayName(),
            kind: EventPhotoKind::from($row['kind']),
            path: $row['path'],
            uploaderId: $row['uploader_id'],
        );
    }

    /**
     * The Community uploads of :competitionId this viewer's tab lists (a WITH part; bind :competitionId, :now), with
     * `mine`, `hidden` (by the team), `held_now` (waits for a reveal - EventPhotosHold), `blocked` (a block either way
     * between the viewer and the uploader) and `uploader_id` - for the outer select to credit or mask:
     * - anybody but the team: a publicly visible event; their own uploads always (also hidden or held - D16), others'
     *   only when everybody may see them (not hidden, not held while the hold is on) and with no block either way;
     * - the team (manage mode): every upload, also of a draft (its preview) - hidden, held and blocked ones included.
     * Never one its uploader removed while a report waited (evidence only).
     */
    private static function sqlUploads(bool $team, null|string $viewerId): string
    {
        $viewer = self::sqlViewer($viewerId);
        $holdIsOn = EventPhotosHold::sqlIsOn('CAST(:competitionId AS UUID)');
        $blocked = self::sqlBlocked('ep.community_uploader_id', $viewer);
        $community = EventPhotoKind::Community->value;
        $publiclyVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $forViewer = $team ? '' : <<<SQL

        AND {$publiclyVisible}
        AND (
            ep.community_uploader_id = {$viewer}
            OR (ep.hidden_at IS NULL AND NOT (ep.held_for_reveal AND hold.is_on) AND NOT {$blocked})
        )
SQL;

        return <<<SQL
SELECT
        ep.id,
        ep.path,
        ep.created_at,
        ep.community_uploader_id AS uploader_id,
        COALESCE(ep.community_uploader_id = {$viewer}, false) AS mine,
        ep.hidden_at IS NOT NULL AS hidden,
        (ep.held_for_reveal AND hold.is_on) AS held_now,
        {$blocked} AS blocked
    FROM event_photo ep
    JOIN competition c ON c.id = ep.competition_id
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    CROSS JOIN (SELECT {$holdIsOn} AS is_on) hold
    WHERE ep.competition_id = CAST(:competitionId AS UUID)
        AND ep.kind = '{$community}'
        AND ep.removed_by_uploader_at IS NULL{$forViewer}
SQL;
    }

    /**
     * A block either way between the viewer (an SQL uuid, NULL for a guest) and the player in `$playerColumn`
     */
    private static function sqlBlocked(string $playerColumn, string $viewer): string
    {
        return "EXISTS (SELECT 1 FROM user_block ub WHERE (ub.blocker_id = {$viewer} AND ub.blocked_id = {$playerColumn})"
            . " OR (ub.blocker_id = {$playerColumn} AND ub.blocked_id = {$viewer}))";
    }

    /**
     * The viewer's id inlined (checked to be a uuid), NULL for a guest - every comparison with it is then not true
     */
    private static function sqlViewer(null|string $viewerId): string
    {
        if ($viewerId === null || Uuid::isValid($viewerId) === false) {
            return 'CAST(NULL AS UUID)';
        }

        return "CAST('" . strtolower($viewerId) . "' AS UUID)";
    }

    /**
     * The preview card's facts - null for an event that is not publicly visible (its card is not found). Three statements.
     */
    public function cardFacts(string $competitionId): null|EventPhotosCardFacts
    {
        if (Uuid::isValid($competitionId) === false) {
            return null;
        }

        $publiclyVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;

        /** @var false|array{name: string, series_name: null|string, date_from: null|string, date_to: null|string} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT c.name, cs.name AS series_name, c.date_from, c.date_to
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.id = :competitionId
    AND {$publiclyVisible}
SQL, ['competitionId' => $competitionId]);

        if ($row === false) {
            return null;
        }

        $card = $this->communityCard($competitionId);
        $official = $this->officialForEverybody($competitionId);
        $reference = new CompetitionReference(name: $row['name'], slug: null, seriesName: $row['series_name']);

        return new EventPhotosCardFacts(
            competitionId: strtolower($competitionId),
            title: $reference->displayName(),
            dateFrom: $row['date_from'] !== null ? new DateTimeImmutable($row['date_from']) : null,
            dateTo: $row['date_to'] !== null ? new DateTimeImmutable($row['date_to']) : null,
            covers: self::cardCovers($official['covers'], $card['covers']),
            count: $official['count'] + $card['count'],
        );
    }

    /**
     * What everybody sees of the Community tab - for nobody in particular, so a kept card is the same for whoever asks:
     * the newest photos (a finish's cover, an upload) in the tab's order (at most PhotoCollageCard::MAX_PHOTOS) and how
     * many photos it has. A guest's Community page lists exactly this (no allow list, no blocks, no uploads of their
     * own): its page links the card version of what it shows. One statement.
     *
     * @return array{covers: list<string>, count: int}
     */
    private function communityCard(string $competitionId): array
    {
        $maxPhotos = PhotoCollageCard::MAX_PHOTOS;
        $uploads = self::sqlUploads(false, null);
        $query = $this->getSharedResultPhotos->communityOfCompetitionListing(forEveryone: true) . <<<SQL
,
upload AS (
    {$uploads}
),
item AS (
    SELECT photo.path, photo.position, photo.solved_at, photo.tracked_at AS listed_at, photo.id FROM photo
    UNION ALL
    SELECT upload.path, 1, upload.created_at, upload.created_at, upload.id FROM upload
)
SELECT
    (SELECT COUNT(*) FROM item) AS count,
    ARRAY_TO_JSON(ARRAY(
        SELECT item.path FROM item
        WHERE item.position = 1
        ORDER BY item.solved_at DESC, item.listed_at DESC, item.id DESC
        LIMIT {$maxPhotos}
    )) AS covers
SQL;

        /** @var array{count: int|string, covers: string} $row */
        $row = $this->database->fetchAssociative($query, [
            'competitionId' => strtolower($competitionId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        /** @var list<string> $covers */
        $covers = Json::decode($row['covers'], forceArrays: true);

        return ['covers' => $covers, 'count' => (int) $row['count']];
    }

    /**
     * The card's photos: the first Official ones in the team's order when the event has any, else the newest Community
     * finishes' covers - the same rule on the page (its og:image version) and on the card
     *
     * @param list<string> $officialCovers
     * @param list<string> $communityCovers
     * @return list<string>
     */
    public static function cardCovers(array $officialCovers, array $communityCovers): array
    {
        return $officialCovers !== [] ? $officialCovers : $communityCovers;
    }

    /**
     * What everybody sees of the Official tab: the first photos in the team's order (at most
     * PhotoCollageCard::MAX_PHOTOS) and how many. One statement.
     *
     * @return array{covers: list<string>, count: int}
     */
    private function officialForEverybody(string $competitionId): array
    {
        $official = self::sqlOfficial();
        $maxCovers = PhotoCollageCard::MAX_PHOTOS;

        /** @var array{count: int|string, covers: string} $row */
        $row = $this->database->fetchAssociative(<<<SQL
WITH official AS (
    {$official}
)
SELECT
    (SELECT COUNT(*) FROM official WHERE official.for_everybody) AS count,
    ARRAY_TO_JSON(ARRAY(
        SELECT official.path FROM official
        WHERE official.for_everybody
        ORDER BY official.sort NULLS LAST, official.created_at, official.id
        LIMIT {$maxCovers}
    )) AS covers
SQL, [
            'competitionId' => strtolower($competitionId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        /** @var list<string> $covers */
        $covers = Json::decode($row['covers'], forceArrays: true);

        return ['covers' => $covers, 'count' => (int) $row['count']];
    }
}
