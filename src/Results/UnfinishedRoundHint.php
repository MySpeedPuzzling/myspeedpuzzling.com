<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The round an unfinished result would be recorded against (UnfinishedResultHint) - what the add/edit form needs to
 * decide whether "I didn't finish within the time limit" is a question worth asking
 * (docs/features/competitions-management/unfinished-results-plan.md, "Refined 2026-11-16" rules 1-2). The round's name
 * and limit are public on the event page; nothing about the puzzle is in it.
 *
 * Its limit may be unknown ("Typed time limit", Jan 2026-11-30): the round has none yet, or the event has no round for the
 * puzzle and solo/pair/team ($name null) - the form then asks the limit with the pieces placed (asksLimit()), and offers
 * the switch whatever time is typed (a time within an unknown limit cannot be told apart).
 */
readonly final class UnfinishedRoundHint
{
    public function __construct(
        // null = the event has no round for the puzzle and solo/pair/team
        public null|string $name,
        // null = not known yet - the player types it
        public null|int $minutesLimit,
        // solo / duo / team (RoundCategory)
        public string $category,
    ) {
    }

    public function asksLimit(): bool
    {
        return $this->minutesLimit === null;
    }

    public function limitSeconds(): null|int
    {
        return $this->minutesLimit !== null ? $this->minutesLimit * 60 : null;
    }

    /**
     * The question is asked while the time is empty or over the limit - a time within it obviously finished. A limit not
     * known yet: always (it cannot be told)
     */
    public function asksFor(int $typedSeconds): bool
    {
        $limitSeconds = $this->limitSeconds();

        return $limitSeconds === null || $typedSeconds <= 0 || $typedSeconds > $limitSeconds;
    }

    /**
     * The JSON the hint endpoint answers and the form is rendered with. A page of the release before ("minutesLimit" only)
     * reads a round without a limit as no round - it asks nothing, as before.
     *
     * @return array{name: null|string, minutesLimit: null|int, category: string, asksLimit: bool}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'minutesLimit' => $this->minutesLimit,
            'category' => $this->category,
            'asksLimit' => $this->asksLimit(),
        ];
    }
}
