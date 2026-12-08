<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nette\Utils\Json;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\EventPhotosCardFacts;
use SpeedPuzzling\Web\Results\EventPhotosSummary;
use SpeedPuzzling\Web\Results\OfficialEventPhoto;
use SpeedPuzzling\Web\Results\SharedResultPhoto;
use SpeedPuzzling\Web\Services\Card\PhotoCollageCard;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosHold;
use SpeedPuzzling\Web\Value\EventPhotoKind;

/**
 * An event's photos (docs/features/galleries.md §5.1): its Photos page's tabs and its preview card.
 * - Community: the shared finish photos of the event's results (GetSharedResultPhotos::communityOfCompetition() - shown
 *   to others for this viewer, minus the players they blocked (HiddenPlayers), never "needs verification", a publicly
 *   visible event, minus the puzzles a round of the event still keeps back and the finishes its team hid). Players'
 *   uploads join with E3.
 * - Official (E2): the team's uploads, `event_photo` rows of kind `official`, in the team's order - credited to nobody,
 *   and for anybody but the team never one held for a reveal (EventPhotosHold).
 *
 * `$team` = the event's team (CompetitionEditVoter::COMPETITION_EDIT): the finishes it hid are listed too, marked; every
 * official photo, a held one marked.
 */
readonly final class GetEventPhotos
{
    public function __construct(
        private GetSharedResultPhotos $getSharedResultPhotos,
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * One statement - the team two (how many photos it hid, so its counts say what others see): the Community photos and,
     * beside them, the Official ones (EventPhotosSummary). For anybody but the team Official counts only what everybody
     * sees - a photo held for a reveal (EventPhotosHold) is in no count, no tab and no card of theirs.
     */
    public function summary(string $competitionId, bool $team): EventPhotosSummary
    {
        if (Uuid::isValid($competitionId) === false) {
            return new EventPhotosSummary(official: 0, community: 0);
        }

        $official = self::sqlOfficial();
        $maxCovers = PhotoCollageCard::MAX_PHOTOS;
        $viewerCount = $team ? 'COUNT(*)' : 'COUNT(*) FILTER (WHERE official.for_everybody)';
        $query = $this->getSharedResultPhotos->communityOfCompetitionListing($team) . <<<SQL
,
official AS (
    {$official}
)
SELECT
    (SELECT COUNT(*) FROM photo) AS community,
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

        /** @var array{community: int|string, official: int|string, held_official: int|string, official_for_everybody: int|string, official_covers: string} $row */
        $row = $this->database->fetchAssociative($query, [
            'competitionId' => strtolower($competitionId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        $community = (int) $row['community'];
        $shown = $team ? $this->getSharedResultPhotos->summaryOfCompetition($competitionId)->count : $community;
        /** @var list<string> $covers */
        $covers = Json::decode($row['official_covers'], forceArrays: true);

        return new EventPhotosSummary(
            official: (int) $row['official'],
            community: $community,
            hiddenCommunity: max(0, $community - $shown),
            heldOfficial: $team ? (int) $row['held_official'] : 0,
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
     * A page of the Community tab, newest first. One statement.
     *
     * @return list<SharedResultPhoto>
     */
    public function community(string $competitionId, bool $team, int $limit, int $offset): array
    {
        return $this->getSharedResultPhotos->communityOfCompetition($competitionId, $limit, $offset, withHidden: $team);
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

        $card = $this->getSharedResultPhotos->cardOfCompetition($competitionId);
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
