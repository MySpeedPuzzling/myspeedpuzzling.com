<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\EventsViewerData;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RegistrationStep;
use SpeedPuzzling\Web\Value\RoundRegistrationState;

/**
 * The viewer's own relation to events in one statement (docs/features/events-page/implementation-plan.md, 1.4):
 * going (the going rule), their step in a registration, followed events, series and organizations, organised events, series and organizations
 * (created or maintained - drafts, waiting for approval and rejected ones included). The team of an organization
 * organises its series and one-time events too (docs/features/organizations/README.md). Each organised item carries the
 * organization it is under. The events they referee (RefereedCompetitions). Only ids, never other players.
 */
readonly final class GetEventsViewerData
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function forPlayer(string $playerId): EventsViewerData
    {
        if (Uuid::isValid($playerId) === false) {
            return new EventsViewerData();
        }

        $going = CompetitionParticipantGoing::sql('cp');
        $teamOrganizations = <<<SQL
(SELECT team_o.id FROM organization team_o WHERE team_o.added_by_player_id = :playerId
    UNION SELECT team_om.organization_id FROM organization_maintainer team_om WHERE team_om.player_id = :playerId)
SQL;

        $refereed = RefereedCompetitions::SQL;
        $waitlisted = RegistrationStatus::Waitlisted->value;
        $isWaiting = RoundRegistrationState::sqlIsWaiting('crr', 'cp');
        $isPageLinked = RegistrationPageIsLinked::sql('c', 'c_series');
        $query = <<<SQL
SELECT 'going' AS kind, cp.competition_id::text AS id, NULL::text AS series_id, NULL::text AS organization_id, NULL::text AS name, NULL::text AS slug
FROM competition_participant cp
WHERE cp.player_id = :playerId AND {$going}
UNION ALL
-- Events that manage registration: on the waitlist, or in - with a round where people choose their rounds
-- (EventRegistration::step())
SELECT CASE WHEN cp.registration_status = '{$waitlisted}' THEN 'waitlisted' ELSE 'registered' END, cp.competition_id::text, NULL, NULL,
    -- The card leads to "Your registration" (EventRegistration::hasPageOfItsOwn())
    CASE WHEN {$isPageLinked} THEN 'page' END, NULL
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id AND c.registration_managed
LEFT JOIN competition_series c_series ON c_series.id = c.series_id
WHERE cp.player_id = :playerId
    AND cp.deleted_at IS NULL
    AND (
        cp.registration_status = '{$waitlisted}'
        OR c.registration_by_round = false
        OR EXISTS (SELECT 1 FROM competition_participant_round cpr WHERE cpr.participant_id = cp.id)
        OR EXISTS (SELECT 1 FROM competition_round_registration crr WHERE crr.participant_id = cp.id AND crr.round_id IS NOT NULL AND {$isWaiting})
    )
UNION ALL
SELECT 'follow_competition', fc.competition_id::text, NULL, NULL, NULL, NULL
FROM followed_competition fc
WHERE fc.player_id = :playerId AND fc.competition_id IS NOT NULL
UNION ALL
SELECT 'follow_series', fc.series_id::text, NULL, NULL, NULL, NULL
FROM followed_competition fc
WHERE fc.player_id = :playerId AND fc.series_id IS NOT NULL
UNION ALL
SELECT 'follow_organization', fc.organization_id::text, NULL, NULL, NULL, NULL
FROM followed_competition fc
WHERE fc.player_id = :playerId AND fc.organization_id IS NOT NULL
UNION ALL
SELECT 'organize_competition', c.id::text, c.series_id::text, COALESCE(c.organization_id, cs.organization_id)::text, NULL, NULL
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.added_by_player_id = :playerId
    OR EXISTS (SELECT 1 FROM competition_maintainer cm WHERE cm.competition_id = c.id AND cm.player_id = :playerId)
    OR (c.series_id IS NULL AND c.organization_id IN {$teamOrganizations})
UNION ALL
SELECT 'organize_series', cs.id::text, NULL, cs.organization_id::text, NULL, NULL
FROM competition_series cs
WHERE cs.added_by_player_id = :playerId
    OR EXISTS (SELECT 1 FROM competition_series_maintainer csm WHERE csm.competition_series_id = cs.id AND csm.player_id = :playerId)
    OR cs.organization_id IN {$teamOrganizations}
UNION ALL
-- Its name and slug for the "My organization" button of the events page header
SELECT 'organize_organization', o.id::text, NULL, NULL, o.name, o.slug
FROM organization o
WHERE o.id IN {$teamOrganizations}
UNION ALL
-- Whether the header shows "Your leagues": a league of one of those organizations or series
(SELECT 'organize_league', l.id::text, NULL, NULL, NULL, NULL
FROM league l
LEFT JOIN competition_series cs ON cs.id = l.series_id
WHERE l.organization_id IN {$teamOrganizations}
    OR cs.added_by_player_id = :playerId
    OR EXISTS (SELECT 1 FROM competition_series_maintainer csm WHERE csm.competition_series_id = cs.id AND csm.player_id = :playerId)
    OR cs.organization_id IN {$teamOrganizations}
LIMIT 1)
UNION ALL
SELECT 'referee_competition', refereed.id::text, NULL, NULL, NULL, NULL FROM ({$refereed}) refereed
SQL;

        $going = [];
        $followedCompetitions = [];
        $followedSeries = [];
        $followedOrganizations = [];
        $organizedCompetitions = [];
        $organizedSeries = [];
        $organizedOrganizations = [];
        $organizationOfItem = [];
        $organizationLinks = [];
        $organizesLeagues = false;
        $refereedCompetitions = [];
        $registrationSteps = [];
        $registrationPages = [];

        /** @var array<string, null|string|int|bool> $row */

        foreach ($this->database->executeQuery($query, ['playerId' => $playerId, 'refereedSince' => RefereedCompetitions::since($this->clock->now())])->fetchAllAssociative() as $row) {
            $id = strtolower((string) $row['id']);
            $seriesId = is_string($row['series_id']) ? strtolower($row['series_id']) : null;

            if (is_string($row['organization_id'])) {
                $organizationOfItem[$id] = strtolower($row['organization_id']);
            }

            match ($row['kind']) {
                'going' => $going[$id] = $id,
                'registered' => $registrationSteps[$id] = RegistrationStep::Registered,
                'waitlisted' => $registrationSteps[$id] ??= RegistrationStep::Waitlisted,
                'follow_competition' => $followedCompetitions[$id] = $id,
                'follow_series' => $followedSeries[$id] = $id,
                'follow_organization' => $followedOrganizations[$id] = $id,
                'organize_competition' => $organizedCompetitions[$id] = $seriesId,
                'organize_series' => $organizedSeries[$id] = $id,
                'organize_organization' => $organizedOrganizations[$id] = $id,
                'organize_league' => $organizesLeagues = true,
                'referee_competition' => $refereedCompetitions[$id] = $id,
                default => null,
            };

            if (($row['kind'] === 'registered' || $row['kind'] === 'waitlisted') && $row['name'] === 'page') {
                $registrationPages[$id] = $id;
            }

            if ($row['kind'] === 'organize_organization' && is_string($row['name']) && is_string($row['slug'])) {
                $organizationLinks[$id] = ['name' => $row['name'], 'slug' => $row['slug']];
            }
        }

        return new EventsViewerData(
            goingCompetitionIds: array_values($going),
            followedCompetitionIds: array_values($followedCompetitions),
            followedSeriesIds: array_values($followedSeries),
            organizedCompetitions: $organizedCompetitions,
            organizedSeriesIds: array_values($organizedSeries),
            followedOrganizationIds: array_values($followedOrganizations),
            organizedOrganizationIds: array_values($organizedOrganizations),
            organizationOfItem: $organizationOfItem,
            organizationLinks: $organizationLinks,
            organizesLeagues: $organizesLeagues,
            refereedCompetitionIds: array_values($refereedCompetitions),
            registrationSteps: $registrationSteps,
            registrationPageCompetitionIds: array_values($registrationPages),
        );
    }
}
