<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Results\EventSetupFacts;
use SpeedPuzzling\Web\Value\EventCollectionAdders;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * One event's settings in counts for its organiser (one statement) - organiser pages only, the caller has checked
 * COMPETITION_EDIT.
 */
readonly final class GetEventSetupFacts
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     */
    public function of(string $competitionId): EventSetupFacts
    {
        $going = CompetitionParticipantGoing::sql('cp');
        $official = EventPhotoKind::Official->value;
        $checkInsWaiting = GetVenueCheckInsWaiting::countSql('c.id');
        $joinSource = ParticipantSource::JoinLink->value;
        $joinVia = ParticipantLinkMethod::JoinLink->value;

        $query = <<<SQL
SELECT
    c.date_from, c.date_to, c.registration_managed, c.capacity, c.registration_opens_at, c.registration_closes_at,
    c.registration_timezone, c.location_country_code, cs.location_country_code AS series_country_code, c.participant_names,
    (SELECT COUNT(*) FROM competition_participant cp WHERE cp.competition_id = c.id AND {$going}) AS participants,
    -- As the participants sheet counts them (ParticipantsSheetState::linkCounts())
    (SELECT COUNT(*) FROM competition_participant cp WHERE cp.competition_id = c.id AND cp.deleted_at IS NULL AND cp.player_id IS NULL) AS not_linked,
    (SELECT COUNT(*) FROM competition_referee r WHERE r.competition_id = c.id) AS referees,
    (SELECT COUNT(*) FROM competition_page_section s WHERE s.competition_id = c.id) AS page_sections,
    (SELECT COUNT(*) FROM competition_page_section s WHERE s.competition_id = c.id AND s.visible = false) AS hidden_page_sections,
    (SELECT COUNT(*) FROM event_photo p WHERE p.competition_id = c.id AND p.kind = '{$official}' AND p.hidden_at IS NULL) AS official_photos,
    (SELECT COUNT(*) FROM competition_display d WHERE d.competition_id = c.id) AS displays,
    (SELECT COUNT(*) FROM competition_division dv WHERE dv.competition_id = c.id) AS divisions,
    (SELECT ec.who_can_add FROM event_collection ec WHERE ec.competition_id = c.id AND ec.enabled) AS collection_adders,
    EXISTS (SELECT 1 FROM event_collection ec WHERE ec.series_id = c.series_id AND ec.enabled) AS series_has_collection,
    EXISTS (SELECT 1 FROM online_venue v WHERE v.organization_id = COALESCE(c.organization_id, cs.organization_id)) AS has_online_venue,
    {$checkInsWaiting} AS check_ins_waiting,
    EXISTS (SELECT 1 FROM online_round o INNER JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = c.id) AS uses_online_timing,
    c.online_join_token,
    -- Who came through the join link - CountOnlineJoiners' rule; counted only while the link is on
    CASE WHEN c.online_join_token IS NULL THEN 0 ELSE (
        SELECT COUNT(*) FROM competition_participant cp
        WHERE cp.competition_id = c.id AND cp.deleted_at IS NULL AND (cp.source = '{$joinSource}' OR cp.connected_via = '{$joinVia}')
    ) END AS online_joiners
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.id = :competitionId
SQL;

        /** @var false|array{date_from: null|string, date_to: null|string, registration_managed: bool, capacity: null|int, registration_opens_at: null|string, registration_closes_at: null|string, registration_timezone: null|string, location_country_code: null|string, series_country_code: null|string, participant_names: null|string, participants: int, not_linked: int, referees: int, page_sections: int, hidden_page_sections: int, official_photos: int, displays: int, divisions: int, collection_adders: null|string, series_has_collection: bool, has_online_venue: bool, check_ins_waiting: int, uses_online_timing: bool, online_join_token: null|string, online_joiners: int} $row */
        $row = $this->database->executeQuery($query, ['competitionId' => $competitionId])->fetchAssociative();

        if ($row === false) {
            throw new CompetitionNotFound();
        }

        $instant = static fn (null|string $value): null|DateTimeImmutable => $value !== null ? new DateTimeImmutable($value, new DateTimeZone('UTC')) : null;

        return new EventSetupFacts(
            participants: $row['participants'],
            registration: $row['registration_managed'] ? RegistrationAvailability::ofWindow(
                $this->clock->now(),
                $instant($row['registration_opens_at']),
                $instant($row['registration_closes_at']),
                RegistrationAvailability::eventEndsAt($instant($row['date_from']), $instant($row['date_to']), RoundTimezone::resolve($row['registration_timezone'], $row['location_country_code'], $row['series_country_code'])),
            ) : null,
            capacity: $row['capacity'],
            participantNames: $row['participant_names'] !== null ? ParticipantNamesShown::tryFrom($row['participant_names']) : null,
            referees: $row['referees'],
            pageSections: $row['page_sections'],
            hiddenPageSections: $row['hidden_page_sections'],
            officialPhotos: $row['official_photos'],
            displays: $row['displays'],
            collectionAdders: $row['collection_adders'] !== null ? EventCollectionAdders::tryFrom($row['collection_adders']) : null,
            seriesHasCollection: $row['series_has_collection'],
            hasOnlineVenue: $row['has_online_venue'],
            checkInsWaiting: $row['check_ins_waiting'],
            divisions: $row['divisions'],
            onlineJoinToken: $row['online_join_token'],
            onlineJoiners: $row['online_joiners'],
            usesOnlineTiming: $row['uses_online_timing'],
            notLinked: $row['not_linked'],
        );
    }
}
