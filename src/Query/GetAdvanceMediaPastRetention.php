<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;

/**
 * The pictures of solves recorded in advance whose retention is over (docs/features/online-competitions/venue-parts.md
 * §7 "Retention"): each kind's days count **from the end of the round**, not from the upload - the hosts look at them
 * shortly before the event and after it. The round's end is the stop or the time limit of its stopwatch; a round that has
 * not run (yet) ends as planned, so a postponed round keeps them longer - and its pictures of the solve stay
 * NEVER_RAN_DAYS, for a host who releases by hand.
 *
 * A solve begun after the round ("Also after the round") proves nothing about the round's day: its days count from the end of
 * its own - the sending (as the consent says), its time limit when it was never sent - so the hosts still find the pictures
 * of the last day.
 *
 * One page in the prune's order (created, id) after its cursor - PruneOnlineMediaHandler puts it among the live ones.
 */
readonly final class GetAdvanceMediaPastRetention
{
    // A round whose clock never started may still be judged and released by hand (AdvanceRunRelease::mayReleaseByHand): the
    // pictures of the solve stay this long after its planned end, not the 7 days of a round that ran
    public const int NEVER_RAN_DAYS = 30;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array{timelapse: DateTimeImmutable, video: DateTimeImmutable, evidence: DateTimeImmutable} $endedBefore per kind
     * @return list<string>
     */
    public function page(array $endedBefore, null|DateTimeImmutable $afterCreatedAt, null|string $afterId, int $limit): array
    {
        $neverRanDays = self::NEVER_RAN_DAYS;
        $noLimit = OnlineAdvanceRun::NO_LIMIT_MINUTES;
        $stopped = RoundStopwatchStatus::STOPPED;
        $after = $afterCreatedAt !== null && $afterId !== null ? 'AND (m.created_at, m.id) > (:afterCreatedAt, :afterId)' : '';

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            <<<SQL
SELECT m.id
FROM online_entry_media m
INNER JOIN online_advance_run run ON run.id = m.advance_run_id
INNER JOIN online_entry oe ON oe.id = m.online_entry_id
INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
INNER JOIN competition_round r ON r.id = cpr.round_id
CROSS JOIN LATERAL (
    SELECT LEAST(
        COALESCE(r.stopwatch_started_at, r.starts_at) + make_interval(mins => COALESCE(r.minutes_limit, {$noLimit})),
        CASE WHEN r.stopwatch_status = '{$stopped}' THEN r.stopwatch_stopped_at END
    ) AS ended_at
) round_ended
CROSS JOIN LATERAL (
    SELECT CASE
        WHEN r.stopwatch_started_at IS NOT NULL AND COALESCE(TO_TIMESTAMP(run.started_at_ms / 1000.0) AT TIME ZONE 'UTC', run.created_at) >= round_ended.ended_at
        THEN GREATEST(round_ended.ended_at, run.created_at, COALESCE(run.sent_at, TO_TIMESTAMP(run.ends_at_ms / 1000.0) AT TIME ZONE 'UTC'))
        ELSE round_ended.ended_at
    END AS ended_at
) round_end
WHERE m.advance_run_id IS NOT NULL
    AND round_end.ended_at < CASE
        WHEN m.kind IN (:timelapse, :video) AND r.stopwatch_started_at IS NULL THEN LEAST(:videoBefore::timestamp, :now::timestamp - make_interval(days => {$neverRanDays}))
        WHEN m.kind = :timelapse THEN :timelapseBefore::timestamp
        WHEN m.kind = :video THEN :videoBefore::timestamp
        ELSE :evidenceBefore::timestamp
    END
    {$after}
ORDER BY m.created_at, m.id
LIMIT {$limit}
SQL,
            [
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'timelapse' => OnlineMediaKind::TimelapseChunk->value,
                'video' => OnlineMediaKind::TimelapseVideo->value,
                'timelapseBefore' => $endedBefore['timelapse']->format('Y-m-d H:i:s'),
                'videoBefore' => $endedBefore['video']->format('Y-m-d H:i:s'),
                'evidenceBefore' => $endedBefore['evidence']->format('Y-m-d H:i:s'),
                ...($after === '' ? [] : ['afterCreatedAt' => $afterCreatedAt->format('Y-m-d H:i:s'), 'afterId' => $afterId]),
            ],
        );

        return $ids;
    }
}
