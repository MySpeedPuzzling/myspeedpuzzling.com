<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetTeamWish;
use SpeedPuzzling\Web\Value\RegistrationQuestionRound;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundStartWindow;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\TeamWishState;

/** Everybody asked for on a free place of a pair or team of an event, for its organisers alone (registration.md "Own questions") */
readonly final class GetTeamWishes
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Those an organiser has to answer: the sheet lists them the same way, nobody while the pair or team is full
     *
     * @return list<ParticipantsSheetTeamWish>
     */
    public function waitingAt(string $competitionId): array
    {
        return array_values(array_filter(
            $this->atEvent($competitionId),
            static fn (ParticipantsSheetTeamWish $wish): bool => $wish->state === TeamWishState::Waiting && $wish->members < $wish->places,
        ));
    }

    /**
     * @return array<string, ParticipantsSheetTeamWish> the oldest first; without those whose asker has left the pair or team, and of rounds that have begun
     */
    public function atEvent(string $competitionId): array
    {
        $isAskerIn = TeammateWishWaits::sqlIsAskerIn('wish');
        $isPersonIn = TeammateWishWaits::sqlIsPersonIn('wish');
        $query = <<<SQL
SELECT wish.id,
    wish.team_id,
    wish.name,
    wish.player_id,
    wish.asked_by_id,
    wish.added_as_id,
    wish.declined_at IS NOT NULL AS is_declined,
    {$isPersonIn} AS is_in,
    (
        SELECT COUNT(*)
        FROM competition_participant_round member
        INNER JOIN competition_participant person ON person.id = member.participant_id
        WHERE member.team_id = team.id AND person.deleted_at IS NULL
    ) AS members,
    round.id AS round_id,
    round.category,
    round.team_size,
    round.starts_at,
    round.timezone,
    round.start_time_known,
    round.day_known,
    round.stopwatch_status,
    round.stopwatch_started_at,
    event.location_country_code AS country_code,
    series.location_country_code AS series_country_code
FROM competition event
LEFT JOIN competition_series series ON series.id = event.series_id
INNER JOIN competition_round round ON round.competition_id = event.id
INNER JOIN competition_team team ON team.round_id = round.id
INNER JOIN competition_team_wish wish ON wish.team_id = team.id
WHERE event.id = :competitionId
    AND {$isAskerIn}
ORDER BY wish.asked_at, wish.id
SQL;

        /** @var list<array{id: string, team_id: string, name: string, player_id: null|string, asked_by_id: string, added_as_id: null|string, is_declined: bool, is_in: bool, members: int, round_id: string, category: string, team_size: null|int, starts_at: string, timezone: null|string, start_time_known: bool, day_known: bool, stopwatch_status: null|string, stopwatch_started_at: null|string, country_code: null|string, series_country_code: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, ['competitionId' => $competitionId]);
        $now = $this->clock->now();
        $wishes = [];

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

            if ($isAhead === false) {
                continue;
            }

            $wishes[strtolower($row['id'])] = new ParticipantsSheetTeamWish(
                id: strtolower($row['id']),
                roundId: strtolower($row['round_id']),
                teamId: strtolower($row['team_id']),
                name: $row['name'],
                playerId: $row['player_id'] !== null ? strtolower($row['player_id']) : null,
                askedById: strtolower($row['asked_by_id']),
                places: RegistrationQuestionRound::partnersOf(RoundCategory::from($row['category'])->expectedTeamSize($row['team_size'])) + 1,
                state: match (true) {
                    $row['is_in'] => TeamWishState::Added,
                    $row['is_declined'] => TeamWishState::Declined,
                    default => TeamWishState::Waiting,
                },
                members: $row['members'],
                addedAsId: $row['added_as_id'] !== null ? strtolower($row['added_as_id']) : null,
            );
        }

        return $wishes;
    }
}
