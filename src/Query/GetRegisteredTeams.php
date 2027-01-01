<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\RegisteredTeam;
use SpeedPuzzling\Web\Results\RoundPayment;

/**
 * The pairs and teams of rounds where one person registers the whole one (docs/features/competitions-management/registration.md
 * "One person registers the whole pair or team") - asked by GetRoundRegistrations, and only about such rounds.
 */
readonly final class GetRegisteredTeams
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $roundIds
     *
     * @return array<string, RegisteredTeam> team id => team with places, also one the organisers put together; and
     *     "<round id>|<participant id>" => the team that waits with its captain
     */
    public function ofRounds(array $roundIds): array
    {
        if ($roundIds === []) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('member');

        /** @var list<array{round_id: string, team_id: null|string, id: null|string, captain_id: null|string, places: int, teammates: null|string, name: null|string, paid_at: null|string, people: int, paid_by_people: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    ct.round_id,
    ct.id AS team_id,
    ctr.id,
    captain.id AS captain_id,
    COALESCE(ctr.places, 0) AS places,
    NULL AS teammates,
    NULL AS name,
    ctr.paid_at,
    members.people,
    members.paid_by_people
FROM competition_team ct
LEFT JOIN competition_team_registration ctr ON ctr.team_id = ct.id
-- Removed from the list and somebody else put into the team: the organisers look after it
LEFT JOIN competition_participant captain ON captain.id = ctr.captain_id AND captain.deleted_at IS NULL
CROSS JOIN LATERAL (
    SELECT
        COUNT(*) AS people,
        json_agg(json_build_array(paid.id, paid.paid_at) ORDER BY paid.paid_at, paid.id) FILTER (WHERE paid.id IS NOT NULL) AS paid_by_people
    FROM competition_participant_round cpr
    INNER JOIN competition_participant member ON member.id = cpr.participant_id
    LEFT JOIN competition_round_registration paid ON paid.participant_id = member.id AND paid.round_id = ct.round_id AND paid.paid_at IS NOT NULL
    WHERE cpr.team_id = ct.id AND {$going}
) members
WHERE ct.round_id IN (:roundIds)
UNION ALL
SELECT ctr.round_id, NULL, ctr.id, ctr.captain_id, ctr.places, ctr.teammates::text, ctr.team_name, NULL, 0, NULL
FROM competition_team_registration ctr
WHERE ctr.round_id IN (:roundIds) AND ctr.team_id IS NULL AND ctr.captain_id IS NOT NULL
SQL,
            ['roundIds' => $roundIds],
            ['roundIds' => ArrayParameterType::STRING],
        );
        $teams = [];

        foreach ($rows as $row) {
            $roundId = strtolower($row['round_id']);
            $payments = $row['id'] !== null && $row['paid_at'] !== null ? [new RoundPayment(strtolower($row['id']), $roundId, new DateTimeImmutable($row['paid_at']), isOfTeam: true)] : [];
            /** @var list<array{string, string}> $paidByPeople */
            $paidByPeople = $row['paid_by_people'] !== null ? json_decode($row['paid_by_people'], true, flags: JSON_THROW_ON_ERROR) : [];

            foreach ($paidByPeople as [$paymentId, $paidAt]) {
                $payments[] = new RoundPayment($paymentId, $roundId, new DateTimeImmutable($paidAt));
            }

            /** @var list<array{name: string}> $teammates */
            $teammates = $row['teammates'] !== null ? json_decode($row['teammates'], true, flags: JSON_THROW_ON_ERROR) : [];
            $teams[$row['team_id'] !== null ? strtolower($row['team_id']) : $roundId . '|' . strtolower($row['captain_id'] ?? '')] = new RegisteredTeam(
                teamId: $row['team_id'] !== null ? strtolower($row['team_id']) : null,
                captainParticipantId: $row['captain_id'] !== null ? strtolower($row['captain_id']) : null,
                places: $row['places'],
                people: $row['people'],
                payments: $payments,
                teammates: array_column($teammates, 'name'),
                name: $row['name'],
            );
        }

        return $teams;
    }
}
