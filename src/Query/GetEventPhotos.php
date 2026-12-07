<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\EventPhotosCardFacts;
use SpeedPuzzling\Web\Results\EventPhotosSummary;
use SpeedPuzzling\Web\Results\SharedResultPhoto;

/**
 * An event's photos (docs/features/galleries.md §5.1): its Photos page's tabs and its preview card. E1 reads the shared
 * finish photos of the event's results only (GetSharedResultPhotos::communityOfCompetition() - shown to others for this
 * viewer, minus the players they blocked (HiddenPlayers), never "needs verification", a publicly visible event, minus the
 * puzzles a round of the event still keeps back and the finishes its team hid). Official uploads (E2) and Community
 * uploads (E3) join these reads.
 *
 * `$team` = the event's team (CompetitionEditVoter::COMPETITION_EDIT): the finishes it hid are listed too, marked.
 */
readonly final class GetEventPhotos
{
    public function __construct(
        private GetSharedResultPhotos $getSharedResultPhotos,
        private Connection $database,
    ) {
    }

    /**
     * One statement - the team two (how many photos it hid, so its counts say what others see). Official is 0 until E2:
     * no event_photo row can exist before its uploads.
     */
    public function summary(string $competitionId, bool $team): EventPhotosSummary
    {
        $community = $this->getSharedResultPhotos->summaryOfCompetition($competitionId, withHidden: $team)->count;
        $shown = $team ? $this->getSharedResultPhotos->summaryOfCompetition($competitionId)->count : $community;

        return new EventPhotosSummary(
            official: 0,
            community: $community,
            hiddenCommunity: max(0, $community - $shown),
        );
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
     * The preview card's facts - null for an event that is not publicly visible (its card is not found). Two statements.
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
        $reference = new CompetitionReference(name: $row['name'], slug: null, seriesName: $row['series_name']);

        return new EventPhotosCardFacts(
            competitionId: strtolower($competitionId),
            title: $reference->displayName(),
            dateFrom: $row['date_from'] !== null ? new DateTimeImmutable($row['date_from']) : null,
            dateTo: $row['date_to'] !== null ? new DateTimeImmutable($row['date_to']) : null,
            covers: $card['covers'],
            count: $card['count'],
        );
    }
}
