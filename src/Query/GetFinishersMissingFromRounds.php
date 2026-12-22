<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\OnlineEventType;

/**
 * Who finished an earlier round of the event day and has no entry in the next one (venue.md §3 "As built: no silent
 * gaps", B4) - the hosts' "3 people who finished Solo 1 are not in Pairs 1" on the Online timing page. One statement for
 * every round asked about; a count only, no name.
 *
 * Finished = an official result with a time or placed pieces (did not start is none) - a pair's or team's on its team -,
 * or a Finished tap of the round's current run nobody took back (the tap / undo / run-start rule of
 * GetOnlineRoundsWaiting). A pair's or team's online entry hangs on its captain's row, so the tap counts for every member.
 * Matched by person: somebody in the next round alone, in a pair or in a team is not missing. People going only.
 */
readonly final class GetFinishersMissingFromRounds
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param array<string, list<string>> $earlierRoundsOf next round id => the earlier rounds of its day that started
     *
     * @return array<string, array{count: int, from: list<string>}> next round id => how many are missing, and the earlier
     *     rounds they finished; rounds nobody is missing from are left out
     */
    public function ofRounds(array $earlierRoundsOf): array
    {
        $pairs = [];

        foreach ($earlierRoundsOf as $roundId => $earlierIds) {
            foreach ($earlierIds as $earlierId) {
                if (Uuid::isValid((string) $roundId) && Uuid::isValid($earlierId)) {
                    $pairs[] = ['next' => strtolower((string) $roundId), 'earlier' => strtolower($earlierId)];
                }
            }
        }

        if ($pairs === []) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('cp');

        /** @var list<array{next_id: string, missing: int|string, earlier: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH pair AS (
    SELECT CAST(pair->>'next' AS uuid) AS next_id, CAST(pair->>'earlier' AS uuid) AS earlier_id
    FROM jsonb_array_elements(CAST(:pairs AS jsonb)) pair
),
finisher AS (
    SELECT DISTINCT pair.next_id, pair.earlier_id, cpr.participant_id
    FROM pair
    INNER JOIN competition_round r ON r.id = pair.earlier_id
    INNER JOIN competition_participant_round cpr ON cpr.round_id = r.id
    INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
    LEFT JOIN competition_team ct ON ct.id = cpr.team_id
    WHERE {$going}
        AND NOT EXISTS (
            SELECT 1
            FROM competition_participant_round entered
            WHERE entered.participant_id = cpr.participant_id
                AND entered.round_id = pair.next_id
        )
        AND (
            COALESCE(ct.result_seconds, cpr.result_seconds) IS NOT NULL
            OR COALESCE(ct.result_pieces_placed, cpr.result_pieces_placed) IS NOT NULL
            OR EXISTS (
                SELECT 1
                FROM competition_participant_round holder
                INNER JOIN online_entry oe ON oe.entry_id = holder.id
                INNER JOIN online_entry_event e ON e.online_entry_id = oe.id
                WHERE holder.round_id = r.id
                    AND (holder.id = cpr.id OR holder.team_id = cpr.team_id)
                    AND e.type = :tap
                    AND e.client_ms >= EXTRACT(EPOCH FROM r.stopwatch_started_at) * 1000
                    AND NOT EXISTS (
                        SELECT 1
                        FROM online_entry_event undone
                        WHERE undone.online_entry_id = e.online_entry_id
                            AND undone.type = :undone
                            AND lower(undone.payload->>'eventId') = e.id::text
                    )
            )
        )
)
SELECT next_id, COUNT(DISTINCT participant_id) AS missing, json_agg(DISTINCT earlier_id) AS earlier
FROM finisher
GROUP BY next_id
SQL,
            [
                'pairs' => json_encode($pairs, JSON_THROW_ON_ERROR),
                'tap' => OnlineEventType::FinishButton->value,
                'undone' => OnlineEventType::FinishButtonUndone->value,
            ],
        );

        $missing = [];

        foreach ($rows as $row) {
            /** @var list<string> $from */
            $from = json_decode($row['earlier'], true, flags: JSON_THROW_ON_ERROR);
            $missing[strtolower($row['next_id'])] = ['count' => (int) $row['missing'], 'from' => array_map('strtolower', $from)];
        }

        return $missing;
    }
}
