<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/**
 * Where whoever solves with a run recorded in advance is - they, their pair or team, and the same accounts in other
 * events: the events with online rounds, the cameras they have on and the studios they are invited to
 * (docs/features/online-competitions/venue-parts.md §7 "The camera")
 */
final readonly class GetEventsOfAdvanceRun
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * `inTheHall`: they have a number in the event's live video of these days - others may have their camera on a strip
     *
     * @return array<string, bool> competition id => in the hall
     */
    public function of(string $runId, DateTimeImmutable $now): array
    {
        $people = self::peopleSql('run.id = :run');

        /** @var array<string, bool> $events */
        $events = $this->database->fetchAllKeyValue(
            <<<SQL
SELECT person.competition_id, bool_or(EXISTS (
    SELECT 1 FROM live_video_member member WHERE member.participant_id = person.id AND member.role = 'puzzler' AND member.day BETWEEN :from AND :to
))
FROM ({$people}) person
GROUP BY person.competition_id
SQL,
            ['run' => $runId, 'from' => $now->modify('-1 day')->format('Y-m-d'), 'to' => $now->modify('+1 day')->format('Y-m-d')],
        );

        return $events;
    }

    /**
     * The events whose answers know of the round's runs: its own and those its solvers are in, too
     *
     * @return list<string>
     */
    public function ofRound(string $roundId): array
    {
        $people = self::peopleSql('held.round_id = :round');

        /** @var list<string> $events */
        $events = $this->database->fetchFirstColumn(
            "SELECT DISTINCT person.competition_id FROM ({$people}) person UNION SELECT competition_id FROM competition_round WHERE id = :round",
            ['round' => $roundId],
        );

        return $events;
    }

    /**
     * @return list<array{competition_id: string, participant_id: string, scope: string}>
     */
    public function loungeCamerasOn(string $runId): array
    {
        $people = self::peopleSql('run.id = :run');

        /** @var list<array{competition_id: string, participant_id: string, scope: string}> $cameras */
        $cameras = $this->database->fetchAllAssociative(
            <<<SQL
SELECT person.competition_id, person.id AS participant_id, camera.scope
FROM ({$people}) person
INNER JOIN online_lounge_camera camera ON camera.participant_id = person.id AND camera.turned_off_at IS NULL AND camera.stopped_at IS NULL
ORDER BY camera.scope, person.id
SQL,
            ['run' => $runId],
        );

        return $cameras;
    }

    /**
     * Their invitations to a studio that wait for an answer or are on air
     *
     * @return array<string, string> invite id => participant id
     */
    public function studioInvitesOpen(string $runId): array
    {
        $people = self::peopleSql('run.id = :run');

        /** @var array<string, string> $invites */
        $invites = $this->database->fetchAllKeyValue(
            "SELECT invite.id, person.id AS participant_id FROM ({$people}) person INNER JOIN studio_invite invite ON invite.participant_id = person.id WHERE invite.place = 'studio' AND invite.status IN ('invited', 'joined') ORDER BY invite.id",
            ['run' => $runId],
        );

        return $invites;
    }

    /**
     * Their invitations to a stage that wait for an answer or stand there (venue-parts.md §3 "As built: E2")
     *
     * @return list<array{id: string, participant_id: string, competition_id: string, round_id: string}>
     */
    public function stageInvitesOpen(string $runId): array
    {
        $people = self::peopleSql('run.id = :run');

        /** @var list<array{id: string, participant_id: string, competition_id: string, round_id: string}> $invites */
        $invites = $this->database->fetchAllAssociative(
            "SELECT invite.id, person.id AS participant_id, person.competition_id, invite.round_id FROM ({$people}) person INNER JOIN studio_invite invite ON invite.participant_id = person.id WHERE invite.place = 'stage' AND invite.status IN ('invited', 'joined') ORDER BY invite.id",
            ['run' => $runId],
        );

        return $invites;
    }

    /**
     * Who has a camera on in a lounge, or an open invitation to a studio or a stage, and solves with a run that may keep their camera off
     * (AdvanceCamera decides) - a run of the event, or one in another event of somebody who is in this one
     *
     * @return list<array{run_id: string, participant_id: string}>
     */
    public function peopleSeenOfEvent(string $competitionId): array
    {
        $solvers = OnlineAdvanceSolvers::sql("run.status <> 'dropped' AND run.released_at IS NULL");

        /** @var list<array{run_id: string, participant_id: string}> $people */
        $people = $this->database->fetchAllAssociative(
            <<<SQL
WITH solver AS ({$solvers})
SELECT DISTINCT solver.run_id, person.id AS participant_id
FROM solver
INNER JOIN competition_round round ON round.id = solver.round_id
INNER JOIN competition_participant person ON person.id = solver.participant_id OR person.player_id = solver.player_id
WHERE (round.competition_id = :competition OR person.competition_id = :competition)
    AND (
        EXISTS (SELECT 1 FROM online_lounge_camera camera WHERE camera.participant_id = person.id AND camera.turned_off_at IS NULL AND camera.stopped_at IS NULL)
        OR EXISTS (SELECT 1 FROM studio_invite invite WHERE invite.participant_id = person.id AND invite.status IN ('invited', 'joined'))
    )
ORDER BY solver.run_id, person.id
SQL,
            ['competition' => $competitionId],
        );

        return $people;
    }

    private static function peopleSql(string $runs): string
    {
        $solvers = OnlineAdvanceSolvers::sql($runs);

        return <<<SQL
SELECT person.id, person.competition_id
FROM competition_participant person
WHERE EXISTS (SELECT 1 FROM ({$solvers}) solver WHERE solver.participant_id = person.id OR solver.player_id = person.player_id)
    AND EXISTS (
        SELECT 1 FROM online_round
        INNER JOIN competition_round ON competition_round.id = online_round.round_id
        WHERE competition_round.competition_id = person.competition_id
    )
SQL;
    }
}
