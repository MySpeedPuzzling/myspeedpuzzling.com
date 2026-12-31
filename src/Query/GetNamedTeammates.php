<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\NamedTeammate;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RoundStartWindow;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * Who with an account is named as a teammate, by whom, as far as they may know it (docs/features/competitions-management/registration.md
 * "Named as a teammate"): at a public event, by somebody who has a place in that round - who waits is said nowhere -, before the round
 * begins, with no block between them either way, not after "This is not me", and not once the two are in one pair or team or the asker's is complete without them. Only the question
 * for the pair or team: names in any other question may mean anything.
 */
readonly final class GetNamedTeammates
{
    public function __construct(
        private Connection $database,
        private GetPublicParticipantNames $getPublicParticipantNames,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<NamedTeammate> by the round's start
     */
    public function ofEvent(string $competitionId): array
    {
        return $this->read($competitionId, null);
    }

    /**
     * @return list<NamedTeammate> whoever named this player, by the round's start
     */
    public function whoNamed(string $competitionId, string $playerId): array
    {
        return $this->read($competitionId, $playerId);
    }

    /**
     * @return list<NamedTeammate>
     */
    private function read(string $competitionId, null|string $playerId): array
    {
        $isPublic = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $isGoing = CompetitionParticipantGoing::sql('asker');
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('asker');
        $nameOrder = GetPublicParticipantNames::sqlOrder('asker');
        $onlyPlayer = $playerId !== null ? 'AND named.player_id = :playerId' : '';

        /** @var list<array{player_id: string, asker_id: string, asker_name: string, asker_name_hidden: bool, asker_player_id: string, answered_at: string, participant_names: null|string, round_id: string, round_name: string, generated_name: null|string, starts_at: string, timezone: null|string, start_time_known: bool, day_known: bool, stopwatch_status: null|string, stopwatch_started_at: null|string, country_code: null|string, series_country_code: null|string, was_told: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT DISTINCT
    named.player_id,
    asker.id AS asker_id,
    asker.name AS asker_name,
    {$nameHidden} AS asker_name_hidden,
    {$nameOrder} AS asker_name_order,
    asker.player_id AS asker_player_id,
    answer.answered_at,
    c.participant_names,
    round.id AS round_id,
    round.name AS round_name,
    round.generated_name,
    round.starts_at,
    round.timezone,
    round.start_time_known,
    round.day_known,
    round.stopwatch_status,
    round.stopwatch_started_at,
    c.location_country_code AS country_code,
    cs.location_country_code AS series_country_code,
    EXISTS (
        SELECT 1
        FROM notification told
        INNER JOIN competition_participant told_of ON told_of.id = told.target_competition_participant_id
        WHERE told.player_id = named.player_id
            AND told.type = :type
            AND told.actor_player_id = asker.player_id
            AND told_of.competition_id = c.id
    ) AS was_told
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN competition_registration_question question ON question.competition_id = c.id AND question.kind = :kind AND question.put_aside_at IS NULL
INNER JOIN competition_registration_question_round question_round ON question_round.question_id = question.id
INNER JOIN competition_round round ON round.id = question_round.round_id
INNER JOIN competition_registration_answer answer ON answer.question_id = question.id
INNER JOIN competition_participant asker ON asker.id = answer.participant_id
INNER JOIN competition_registration_named_puzzler named ON named.answer_id = answer.id
WHERE c.id = :competitionId
    {$onlyPlayer}
    AND c.registration_managed
    AND {$isPublic}
    AND {$isGoing}
    AND asker.player_id <> named.player_id
    AND (c.registration_by_round = false OR EXISTS (
        SELECT 1 FROM competition_participant_round place WHERE place.participant_id = asker.id AND place.round_id = round.id
    ))
    AND NOT EXISTS (
        SELECT 1
        FROM competition_participant_round theirs
        INNER JOIN competition_participant_round own ON own.team_id = theirs.team_id AND own.round_id = theirs.round_id
        INNER JOIN competition_participant mate ON mate.id = own.participant_id AND mate.deleted_at IS NULL
        WHERE theirs.participant_id = asker.id AND theirs.round_id = round.id AND mate.player_id = named.player_id
    )
    -- Their pair or team is complete, with others: whom they named before is no news any more (a new name of it is written into this answer too)
    AND (
        SELECT COUNT(*)
        FROM competition_participant_round theirs
        INNER JOIN competition_participant_round place ON place.team_id = theirs.team_id
        INNER JOIN competition_participant mate ON mate.id = place.participant_id AND mate.deleted_at IS NULL
        WHERE theirs.participant_id = asker.id AND theirs.round_id = round.id
    ) < CASE round.category WHEN 'duo' THEN 2 ELSE COALESCE(round.team_size, 1000) END
    AND NOT EXISTS (
        SELECT 1 FROM competition_registration_name_declined declined
        WHERE declined.competition_id = c.id AND declined.named_by_id = asker.player_id AND declined.player_id = named.player_id
    )
    AND NOT EXISTS (
        SELECT 1 FROM user_block between_them
        WHERE (between_them.blocker_id = named.player_id AND between_them.blocked_id = asker.player_id)
            OR (between_them.blocker_id = asker.player_id AND between_them.blocked_id = named.player_id)
    )
ORDER BY round.starts_at, round.id, asker_name_order, asker_id, named.player_id
SQL,
            [
                'competitionId' => $competitionId,
                'kind' => RegistrationQuestionKind::PairOrTeam->value,
                'type' => NotificationType::NamedAsTeammate->value,
                ...($playerId !== null ? ['playerId' => $playerId] : []),
            ],
        );
        $now = $this->clock->now();
        $named = [];

        foreach ($rows as $row) {
            $isAhead = RoundStartWindow::isAhead(
                $now,
                new DateTimeImmutable($row['starts_at']),
                $row['start_time_known'],
                $row['day_known'],
                RoundTimezone::resolve($row['timezone'], $row['country_code'], $row['series_country_code']),
                $row['stopwatch_status'],
                $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at']) : null,
            );

            if ($isAhead) {
                $named[] = new NamedTeammate(
                    $row['player_id'],
                    $row['asker_id'],
                    $this->getPublicParticipantNames->forEvent($competitionId, $row['participant_names'])->name($row['asker_name'], $row['asker_name_hidden']),
                    $row['asker_player_id'],
                    $row['round_id'],
                    $row['round_name'],
                    GeneratedRoundName::fromJson($row['generated_name']),
                    new DateTimeImmutable($row['answered_at']),
                    $row['was_told'],
                );
            }
        }

        return $named;
    }
}
