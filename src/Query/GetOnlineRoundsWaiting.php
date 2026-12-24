<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * What waits for the organiser in the rounds of an event that use online timing (the "Online timing" page) - one statement
 * for all of them:
 * - `to_confirm`: who finished in the round's current run (a tap not taken back; with detection on raised hands too) or
 *   reported their pieces, and is not confirmed yet - or did so after a host removed the confirmed result
 *   (OnlineReviewAssessment::isFinishAfterRemoval()) -, what the review still has to decide. A pair/team counts once, by
 *   the row its online entry hangs on (OnlineTeamEntrants);
 * - `not_entered`: people going to the event who are not in the round - the rule of GetOnlineRoundSetup;
 * - `extra_minutes`: the round's extra time after the limit (extra-time.md) - its phase runs until its end.
 *
 * The tap / undo / run-start rule is also GetFinishersMissingFromRounds' - change both.
 */
readonly final class GetOnlineRoundsWaiting
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<string, array{toConfirm: int, notEntered: int, extraMinutes: null|int}> round id => its numbers
     */
    public function ofCompetition(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('cp');
        $memberGoing = CompetitionParticipantGoing::sql('mp');
        $goingToTheEvent = CompetitionParticipantGoing::sql('p');

        /** @var list<array{round_id: string, to_confirm: int|string, not_entered: int|string, extra_minutes: null|int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    r.id AS round_id,
    o.extra_minutes,
    (
        SELECT COUNT(*)
        FROM competition_participant_round cpr
        INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
        INNER JOIN online_entry oe ON oe.entry_id = cpr.id
        LEFT JOIN competition_team ct ON ct.id = cpr.team_id
        WHERE cpr.round_id = r.id
            AND CASE WHEN r.category = :solo THEN {$going} ELSE ct.online_captain_round_id = cpr.id AND EXISTS (
                SELECT 1
                FROM competition_participant_round m
                INNER JOIN competition_participant mp ON mp.id = m.participant_id
                WHERE m.team_id = ct.id
                    AND {$memberGoing}
            ) END
            AND ((oe.review_status <> :confirmed AND (
                oe.reported_pieces IS NOT NULL
                OR EXISTS (
                    SELECT 1
                    FROM online_entry_event e
                    WHERE e.online_entry_id = oe.id
                        AND (e.type = :tap OR (e.type = :candidate AND o.detection_mode = :detectionOn))
                        AND e.client_ms >= EXTRACT(EPOCH FROM r.stopwatch_started_at) * 1000
                        AND NOT EXISTS (
                            SELECT 1
                            FROM online_entry_event undone
                            WHERE undone.online_entry_id = e.online_entry_id
                                AND undone.type = :undone
                                AND lower(undone.payload->>'eventId') = e.id::text
                        )
                )
            )) OR (oe.review_status = :confirmed AND EXISTS (
                SELECT 1
                FROM online_entry_event e
                CROSS JOIN LATERAL (
                    SELECT
                        COALESCE(ct.result_seconds, cpr.result_seconds) IS NULL
                            AND COALESCE(ct.result_pieces_placed, cpr.result_pieces_placed) IS NULL
                            AND NOT COALESCE(ct.result_did_not_start, cpr.result_did_not_start)
                            AND COALESCE(ct.result_entered_by_id, cpr.result_entered_by_id) IS NOT NULL AS by_person,
                        -- Stored in whole seconds
                        EXTRACT(EPOCH FROM COALESCE(ct.result_entered_at, cpr.result_entered_at)) * 1000 + 1000 AS over_ms
                ) removal
                WHERE e.online_entry_id = oe.id
                    AND e.type IN (:tap, :pieces)
                    AND e.client_ms >= EXTRACT(EPOCH FROM r.stopwatch_started_at) * 1000
                    AND removal.by_person
                    AND e.received_at_ms >= removal.over_ms
                    AND (r.results_published_at IS NULL OR e.client_ms >= removal.over_ms)
                    AND NOT EXISTS (
                        SELECT 1
                        FROM online_entry_event taken_back
                        WHERE taken_back.online_entry_id = e.online_entry_id
                            AND taken_back.type IN (:undone, :continued)
                            AND lower(taken_back.payload->>'eventId') = e.id::text
                    )
            )))
    ) AS to_confirm,
    (
        SELECT COUNT(*)
        FROM competition_participant p
        WHERE p.competition_id = r.competition_id
            AND {$goingToTheEvent}
            AND NOT EXISTS (
                SELECT 1
                FROM competition_participant_round entered
                WHERE entered.participant_id = p.id
                    AND entered.round_id = r.id
            )
    ) AS not_entered
FROM online_round o
INNER JOIN competition_round r ON r.id = o.round_id
WHERE r.competition_id = :competitionId
SQL,
            [
                'competitionId' => strtolower($competitionId),
                'confirmed' => OnlineReviewStatus::Confirmed->value,
                'solo' => RoundCategory::Solo->value,
                'tap' => OnlineEventType::FinishButton->value,
                'undone' => OnlineEventType::FinishButtonUndone->value,
                'continued' => OnlineEventType::FinishButtonContinued->value,
                'pieces' => OnlineEventType::TimeUpPieces->value,
                'candidate' => OnlineEventType::FinishCandidate->value,
                'detectionOn' => OnlineDetectionMode::On->value,
            ],
        );

        $waiting = [];

        foreach ($rows as $row) {
            $waiting[strtolower($row['round_id'])] = [
                'toConfirm' => (int) $row['to_confirm'],
                'notEntered' => (int) $row['not_entered'],
                'extraMinutes' => $row['extra_minutes'] !== null ? (int) $row['extra_minutes'] : null,
            ];
        }

        return $waiting;
    }
}
