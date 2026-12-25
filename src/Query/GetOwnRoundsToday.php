<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\EventAttendance;
use SpeedPuzzling\Web\Results\EventDetail\RoundsTimeline;
use SpeedPuzzling\Web\Results\EventDetail\TimelineRound;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\RoundStatus;

/**
 * The rounds of the event page's timeline the viewer is in that run now or start later today - every one of them: a missing
 * "You're in it" beside another one would read as "you are not in it" (event_parts/_round.html.twig). Never a round that is
 * over; for everybody else the row stays calm.
 */
readonly final class GetOwnRoundsToday
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * One statement, only for somebody who is going while a round runs or is still ahead today. An event of one round needs none:
     * whoever is going to it is in it.
     *
     * @return list<string>
     */
    public function onEventPage(string $competitionId, null|string $playerId, EventAttendance $attendance, RoundsTimeline $timeline): array
    {
        if ($playerId === null || $attendance->isGoing === false) {
            return [];
        }

        $now = $this->clock->now();
        $roundIds = array_values(array_map(
            static fn (TimelineRound $round): string => $round->round->id,
            array_filter($timeline->rounds, static fn (TimelineRound $round): bool => $round->status === RoundStatus::Live
                || ($round->isPast() === false && $round->round->dayKnown && $round->leaf->from == OccurrenceDates::localDay($now, $round->round->timezone))),
        ));

        if ($roundIds === [] || count($timeline->rounds) === 1) {
            return $roundIds;
        }

        $going = CompetitionParticipantGoing::sql('cp');

        /** @var list<string> $own */
        $own = $this->database->fetchFirstColumn(
            <<<SQL
SELECT DISTINCT entry.round_id
FROM competition_participant cp
INNER JOIN competition_participant_round entry ON entry.participant_id = cp.id
WHERE cp.competition_id = :competitionId
    AND cp.player_id = :playerId
    AND entry.round_id IN (:roundIds)
    AND {$going}
SQL,
            ['competitionId' => $competitionId, 'playerId' => $playerId, 'roundIds' => $roundIds],
            ['roundIds' => ArrayParameterType::STRING],
        );

        return $own;
    }
}
