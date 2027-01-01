<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchPartyPace;

/**
 * Everybody at their own pace, as one of them sees it under their own clock. The times of the others only once they are done themselves
 */
readonly final class StopwatchParty
{
    public function __construct(
        public string $stopwatchId,
        // Changes with everything the list shows, so a page knows whether its list is the one of now (GetStopwatchParty::state())
        public string $mark,
        public null|int $startsAtMs,
        private int $nowMs,
        /** @var non-empty-list<StopwatchPartyMember> who is done first, the fastest on top */
        public array $members,
    ) {
    }

    public function hasStarted(): bool
    {
        return $this->startsAtMs !== null;
    }

    /**
     * More than 0 while every phone counts down
     */
    public function beginsInMilliseconds(): int
    {
        return $this->startsAtMs === null ? 0 : max(0, $this->startsAtMs - $this->nowMs);
    }

    public function runsForMilliseconds(): int
    {
        return $this->startsAtMs === null ? 0 : max(0, $this->nowMs - $this->startsAtMs);
    }

    public function startedAt(): null|DateTimeImmutable
    {
        return $this->startsAtMs === null ? null : new DateTimeImmutable('@' . intdiv($this->startsAtMs, 1000));
    }

    /**
     * The same hours as StopwatchKind::canBeJoined(): more people, and the code for them
     */
    public function takesPeople(): bool
    {
        return $this->runsForMilliseconds() < StopwatchKind::HOURS_TO_JOIN * 3_600_000;
    }

    public function me(): null|StopwatchPartyMember
    {
        return array_find($this->members, static fn (StopwatchPartyMember $member): bool => $member->isViewer);
    }

    public function isMine(): bool
    {
        return $this->me()?->isOwner === true;
    }

    public function amIDone(): bool
    {
        return $this->me()?->pace === StopwatchPartyPace::Done;
    }

    /**
     * @return list<StopwatchPartyMember>
     */
    public function others(): array
    {
        return array_values(array_filter($this->members, static fn (StopwatchPartyMember $member): bool => $member->isViewer === false));
    }

    /**
     * @return list<StopwatchPartyMember>
     */
    public function othersAt(string $pace): array
    {
        return array_values(array_filter($this->others(), static fn (StopwatchPartyMember $member): bool => $member->pace->value === $pace));
    }

    public function doneCount(): int
    {
        return count(array_filter($this->members, static fn (StopwatchPartyMember $member): bool => $member->pace === StopwatchPartyPace::Done));
    }

    public function isEverybodyDone(): bool
    {
        return $this->doneCount() === count($this->members);
    }

    /**
     * Who still puzzles stands first in their own list: there is no time of theirs to put them by
     *
     * @return list<StopwatchPartyMember>
     */
    public function list(): array
    {
        $me = $this->me();

        return $me === null || $this->amIDone() ? $this->members : [$me, ...$this->others()];
    }
}
