<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;

/**
 * Whom a participant plays with in the event's pair and team rounds that have not started - "You are in with Ben" on
 * their own competition page (docs/features/online-competitions/venue-parts.md §9). The organiser's names, as the page's
 * own team box shows them (GetOnlineTeamMembers); only for who holds the personal link.
 */
readonly final class GetPartnersAtEvent
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<string, array{round: string, names: string}> round id => its name and the others' names, by start
     */
    public function ofParticipant(string $participantId, DateTimeImmutable $now): array
    {
        if (Uuid::isValid($participantId) === false) {
            return [];
        }

        /** @var list<array{id: string, round: string, names: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            "SELECT round.id, round.name AS round, string_agg(person.name, ', ' ORDER BY person.name) AS names
             FROM competition_participant_round own
             INNER JOIN competition_round round ON round.id = own.round_id
             INNER JOIN online_round online ON online.round_id = round.id
             INNER JOIN competition_participant_round mate ON mate.team_id = own.team_id AND mate.id <> own.id
             INNER JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
             WHERE own.participant_id = :participantId
                AND round.category <> :solo
                AND (round.stopwatch_started_at IS NULL OR round.stopwatch_started_at > CAST(:now AS timestamp))
                AND round.stopwatch_status IS DISTINCT FROM :stopped
             GROUP BY round.id
             ORDER BY round.starts_at, round.id",
            [
                'participantId' => strtolower($participantId),
                'solo' => RoundCategory::Solo->value,
                'stopped' => RoundStopwatchStatus::STOPPED,
                'now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        $partners = [];

        foreach ($rows as $row) {
            $partners[strtolower($row['id'])] = ['round' => $row['round'], 'names' => $row['names']];
        }

        return $partners;
    }
}
