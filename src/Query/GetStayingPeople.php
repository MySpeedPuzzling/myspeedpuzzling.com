<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * Which earlier round the people whose page stays with it are at (NextRoundTaps::staying()), by their row in the next round:
 * a person's own in a solo round, their pair's or team's in the others - a person no host has put into a pair yet has none,
 * and is at the round all the same. One statement.
 */
readonly final class GetStayingPeople
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param array<string, string> $staying participant id => the earlier round's id
     * @return list<array{participantId: string, rowKey: null|string, roundName: string}>
     */
    public function ofRound(string $nextRoundId, array $staying): array
    {
        if ($staying === []) {
            return [];
        }

        /** @var list<array{participant_id: string, row_key: null|string, round_name: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT page.participant_id, COALESCE(entry.team_id, entry.participant_id) AS row_key, earlier.name AS round_name
FROM jsonb_to_recordset(CAST(:pages AS jsonb)) AS page(participant_id uuid, round_id uuid)
INNER JOIN competition_round earlier ON earlier.id = page.round_id
LEFT JOIN competition_participant_round entry ON entry.participant_id = page.participant_id AND entry.round_id = :nextRoundId
ORDER BY earlier.starts_at, earlier.id, page.participant_id
SQL,
            [
                'nextRoundId' => strtolower($nextRoundId),
                'pages' => json_encode(array_map(
                    static fn (string $participantId, string $roundId): array => ['participant_id' => $participantId, 'round_id' => $roundId],
                    array_keys($staying),
                    array_values($staying),
                ), JSON_THROW_ON_ERROR),
            ],
        );

        return array_map(static fn (array $row): array => [
            'participantId' => $row['participant_id'],
            'rowKey' => $row['row_key'],
            'roundName' => $row['round_name'],
        ], $rows);
    }
}
