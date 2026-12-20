<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * The events with online rounds that whoever solves with a run recorded in advance is in - they, their pair or team, and
 * the same accounts elsewhere - and whether a lounge shows a camera of theirs there
 * (docs/features/online-competitions/venue-parts.md §7 "The lounge")
 */
final readonly class GetEventsOfAdvanceRun
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<string, bool> competition id => a lounge camera of theirs is on there
     */
    public function withLoungeCamera(string $runId): array
    {
        $solvers = OnlineAdvanceSolvers::sql('run.id = :run');

        /** @var array<string, bool> $events */
        $events = $this->database->fetchAllKeyValue(
            <<<SQL
WITH solver AS ({$solvers})
SELECT person.competition_id, bool_or(EXISTS (
    SELECT 1 FROM online_lounge_camera camera
    WHERE camera.participant_id = person.id AND camera.turned_off_at IS NULL AND camera.stopped_at IS NULL
))
FROM competition_participant person
WHERE EXISTS (SELECT 1 FROM solver WHERE solver.participant_id = person.id OR solver.player_id = person.player_id)
    AND EXISTS (
        SELECT 1 FROM online_round
        INNER JOIN competition_round ON competition_round.id = online_round.round_id
        WHERE competition_round.competition_id = person.competition_id
    )
GROUP BY person.competition_id
SQL,
            ['run' => $runId],
        );

        return $events;
    }
}
