<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\OfficialEntryProfileState;

/**
 * The signed-in player's official results of one event that could be on their profile (OwnOfficialTimes), by round
 */
readonly final class OwnOfficialTimesOfEvent
{
    /**
     * @param list<OwnOfficialTime> $times those on the profile already included
     */
    public function __construct(
        public CompetitionEvent $event,
        public array $times,
    ) {
    }

    /**
     * What is left to do or to wait for: those to add first - as many as the card on the event's page says -, then those to
     * link, the waiting ones last (nothing to do there), each group by round
     *
     * @return list<OwnOfficialTime>
     */
    public function open(): array
    {
        $open = array_values(array_filter($this->times, static fn (OwnOfficialTime $time): bool => $time->state !== OfficialEntryProfileState::OnProfile));
        $group = static fn (OwnOfficialTime $time): int => match (true) {
            $time->isToAdd() => 0,
            $time->state === OfficialEntryProfileState::Waiting => 2,
            default => 1,
        };
        usort($open, static fn (OwnOfficialTime $a, OwnOfficialTime $b): int => $group($a) <=> $group($b));

        return $open;
    }

    public function countToAdd(): int
    {
        return count(array_filter($this->times, static fn (OwnOfficialTime $time): bool => $time->isToAdd()));
    }
}
