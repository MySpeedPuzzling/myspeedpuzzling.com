<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One clock on several phones, as one of the people in it sees it: the clock, and the others under it
 */
readonly final class SharedStopwatchView
{
    public function __construct(
        public SharedStopwatchState $state,
        /** @var array<string, null|bool|int|string> the clock as its address answers it (SharedStopwatchAnswer::clock()) */
        public array $clock,
        /** @var non-empty-list<StopwatchPartyMember> the owner first */
        public array $members,
        // Who joined may not save it: somebody would be missing in the result, and it is not said who or why. Null: the viewer saves it
        public null|string $savedOnlyBy,
    ) {
    }

    public function me(): StopwatchPartyMember
    {
        return array_find($this->members, static fn (StopwatchPartyMember $member): bool => $member->isViewer) ?? $this->members[0];
    }

    public function owner(): StopwatchPartyMember
    {
        return $this->members[0];
    }

    public function isMine(): bool
    {
        return $this->me()->isOwner;
    }

    /**
     * @return list<StopwatchPartyMember>
     */
    public function others(): array
    {
        return array_values(array_filter($this->members, static fn (StopwatchPartyMember $member): bool => $member->isViewer === false));
    }

    /**
     * @return array<string, string> by what the clock calls them. Who is not in here has no name for the viewer, or is not in it any more
     */
    public function names(): array
    {
        return array_filter(array_column(array_map(static fn (StopwatchPartyMember $member): array => [$member->key, $member->name], $this->members), 1, 0), is_string(...));
    }

    public function nameOf(null|string $key): null|string
    {
        return $this->names()[$key ?? ''] ?? null;
    }

    /**
     * Some of those with an account follow it on their own phone, some do not yet
     *
     * @return array{list<StopwatchPartyMember>, list<StopwatchPartyMember>} who does, and who does not
     */
    public function othersByPhone(): array
    {
        $players = array_filter($this->others(), static fn (StopwatchPartyMember $member): bool => $member->isGuest === false);

        return [
            array_values(array_filter($players, static fn (StopwatchPartyMember $member): bool => $member->hasJoined)),
            array_values(array_filter($players, static fn (StopwatchPartyMember $member): bool => $member->hasJoined === false)),
        ];
    }
}
