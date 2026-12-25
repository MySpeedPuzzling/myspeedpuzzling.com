<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EventAttendance;
use SpeedPuzzling\Web\Results\EventDetail\RoundsTimeline;
use SpeedPuzzling\Web\Results\EventDetail\TimelineRound;
use SpeedPuzzling\Web\Results\EventsPage\WhenLabel;

/**
 * The rounds of the event page's timeline that are the viewer's own and of this moment: running, or the next one and later
 * today. Theirs is marked "Now" / "Next" (event_parts/_round.html.twig); for everybody else the row stays calm.
 */
readonly final class GetOwnRoundsNow
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * One statement, only for somebody who is going while a round is of the moment. An event of one round needs none:
     * whoever is going to it is in it.
     *
     * @return list<string>
     */
    public function onEventPage(string $competitionId, null|string $playerId, EventAttendance $attendance, RoundsTimeline $timeline): array
    {
        if ($playerId === null || $attendance->isGoing === false) {
            return [];
        }

        $roundIds = array_values(array_map(
            static fn (TimelineRound $round): string => $round->round->id,
            array_filter($timeline->rounds, static fn (TimelineRound $round): bool => in_array($round->when?->type, [WhenLabel::LIVE, WhenLabel::TODAY], true)),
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
