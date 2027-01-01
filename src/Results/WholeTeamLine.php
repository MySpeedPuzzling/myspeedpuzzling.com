<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use Collator;

/**
 * One line of the organiser's pages in a round where one person registers the whole pair or team (docs/features/
 * competitions-management/registration.md): a pair or team with its people, or somebody in none. Each takes one of the round's
 * places, is paid once and is given its places at once.
 */
readonly final class WholeTeamLine
{
    private function __construct(
        /** @var non-empty-list<RoundRegistrant> whoever looks after it first */
        public array $people,
        // Null = somebody without a pair or team
        public null|RegisteredTeam $team,
    ) {
    }

    /**
     * @param list<RoundRegistrant> $registrants everybody of the round, those who wait in their order
     *
     * @return list<self> what has places by name, then what waits in its order
     */
    public static function of(array $registrants): array
    {
        $groups = [];

        foreach ($registrants as $registrant) {
            $groups[$registrant->team->teamId ?? $registrant->participantId][] = $registrant;
        }

        $lines = [];

        foreach ($groups as $people) {
            $team = $people[0]->team;
            usort($people, static fn (RoundRegistrant $one, RoundRegistrant $other): int => $team?->isLedBy($other->participantId) <=> $team?->isLedBy($one->participantId));
            $lines[] = new self($people, $team);
        }

        $collator = new Collator('en');
        usort($lines, static fn (self $one, self $other): int => ($one->waitlistPosition() ?? 0) <=> ($other->waitlistPosition() ?? 0)
            ?: (int) $collator->compare($one->name() ?? $one->person()->name, $other->name() ?? $other->person()->name));

        return $lines;
    }

    /** Whom an action of the line is about: a payment or a place of one is everybody's */
    public function person(): RoundRegistrant
    {
        return $this->people[0];
    }

    public function captain(): null|RoundRegistrant
    {
        return $this->team?->isLedBy($this->people[0]->participantId) === true ? $this->people[0] : null;
    }

    public function name(): null|string
    {
        return $this->person()->teamName ?? $this->team?->name;
    }

    /**
     * @return list<string> also who is only written down while it waits
     */
    public function names(): array
    {
        return [...array_map(static fn (RoundRegistrant $person): string => $person->name, $this->people), ...$this->team->teammates ?? []];
    }

    public function isWaiting(): bool
    {
        return $this->person()->isWaiting();
    }

    public function waitlistPosition(): null|int
    {
        return $this->person()->waitlistPosition;
    }

    public function isPaid(): bool
    {
        return array_any($this->people, static fn (RoundRegistrant $person): bool => $person->isPaid());
    }

    public function freePlaces(): int
    {
        return $this->team === null || $this->isWaiting() ? 0 : max(0, $this->team->places - count($this->people));
    }

    /** People who may still be put into it */
    public function roomFor(int $teamSize): int
    {
        return $this->team === null || $this->isWaiting() ? 0 : max(0, $teamSize - count($this->people));
    }

    public function peopleHere(): int
    {
        return count(array_filter($this->people, static fn (RoundRegistrant $person): bool => $person->checkedInAt !== null));
    }
}
