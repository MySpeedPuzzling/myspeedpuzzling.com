<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * Every round of the event a round belongs to, with whether it uses online timing (docs/features/online-competitions/)
 * - what the round tools of the organiser pages need (OnlineRoundTools), read once for all the rounds a page lists.
 * One statement. amongRounds() / ofCompetition(): the online rounds alone - whom the live board's signal goes to
 * (OnlineBoardSignal).
 */
readonly final class GetRoundsWithOnlineTiming
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<string, array{competitionId: string, online: bool}> round id (lower case) => its event and whether
     *                                                                     it uses online timing; empty for an unknown round
     */
    public function sameEventAs(string $roundId): array
    {
        if (Uuid::isValid($roundId) === false) {
            return [];
        }

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cr.id,
    cr.competition_id,
    online_round.id IS NOT NULL AS online
FROM competition_round cr
LEFT JOIN online_round ON online_round.round_id = cr.id
WHERE cr.competition_id = (
    SELECT this_round.competition_id
    FROM competition_round this_round
    WHERE this_round.id = :roundId
)
SQL,
            ['roundId' => strtolower($roundId)],
        );

        $rounds = [];

        foreach ($rows as $row) {
            /** @var array{id: string, competition_id: string, online: bool} $row */
            $rounds[strtolower($row['id'])] = [
                'competitionId' => strtolower($row['competition_id']),
                'online' => $row['online'],
            ];
        }

        return $rounds;
    }

    /**
     * @param list<string> $roundIds
     * @return list<string> those of them with online timing (lower case)
     */
    public function amongRounds(array $roundIds): array
    {
        $roundIds = array_values(array_map(strtolower(...), array_filter($roundIds, static fn (string $id): bool => Uuid::isValid($id))));

        if ($roundIds === []) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT round_id FROM online_round WHERE round_id IN (:roundIds)',
            ['roundIds' => $roundIds],
            ['roundIds' => ArrayParameterType::STRING],
        );

        return array_map(strtolower(...), $ids);
    }

    /**
     * @return list<string> the event's rounds with online timing (lower case)
     */
    public function ofCompetition(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT o.round_id FROM online_round o INNER JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = :competitionId',
            ['competitionId' => strtolower($competitionId)],
        );

        return array_map(strtolower(...), $ids);
    }
}
