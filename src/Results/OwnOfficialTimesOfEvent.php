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
     * @param SavedOfficialTimes $saved what the player saved together a moment ago - for the answer above the list
     */
    public function __construct(
        public CompetitionEvent $event,
        public array $times,
        public SavedOfficialTimes $saved = new SavedOfficialTimes(),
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

    /**
     * The rows with a tick, by round - after the save with those just added, each where it stood
     *
     * @return list<OwnOfficialTime>
     */
    public function together(): array
    {
        return array_values(array_filter($this->times, fn (OwnOfficialTime $time): bool => $time->canBeSavedTogether || $this->wasAddedNow($time)));
    }

    public function countWithTick(): int
    {
        return count(array_filter($this->times, static fn (OwnOfficialTime $time): bool => $time->canBeSavedTogether));
    }

    /**
     * The other open rows, each with its own button - one that could not be saved a moment ago first
     *
     * @return list<OwnOfficialTime>
     */
    public function oneByOne(): array
    {
        $rows = array_values(array_filter($this->open(), static fn (OwnOfficialTime $time): bool => $time->canBeSavedTogether === false));
        usort($rows, fn (OwnOfficialTime $a, OwnOfficialTime $b): int => (int) $this->couldNotBeSavedNow($b) <=> (int) $this->couldNotBeSavedNow($a));

        return $rows;
    }

    /**
     * Every row that could not be saved still stands in the list with a button of its own
     */
    public function notAddedHaveTheirButtons(): bool
    {
        return count(array_filter($this->open(), fn (OwnOfficialTime $time): bool => $time->isOffered() && $this->couldNotBeSavedNow($time))) === count($this->saved->notAdded);
    }

    public function countToAdd(): int
    {
        return count(array_filter($this->times, static fn (OwnOfficialTime $time): bool => $time->isToAdd()));
    }

    /**
     * @param list<OwnOfficialTime> $times
     */
    public function with(array $times, SavedOfficialTimes $saved): self
    {
        return new self($this->event, $times, $saved);
    }

    private function wasAddedNow(OwnOfficialTime $time): bool
    {
        return $time->state === OfficialEntryProfileState::OnProfile && in_array($time->choice()->key(), $this->saved->added, true);
    }

    private function couldNotBeSavedNow(OwnOfficialTime $time): bool
    {
        return in_array($time->choice()->key(), $this->saved->notAdded, true);
    }
}
