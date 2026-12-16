<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\RoundPeople;

/**
 * The answer of CopyRoundPeople: per round who was added to which pair/team and who was left out, why. On a dry run the
 * same, nothing written.
 */
readonly final class CopiedRoundPeople
{
    /**
     * @param list<RoundPeopleOfRound> $rounds in the event's round order
     * @param null|string $changedVersion the sheet's version after the write - the open sheets are told; null when
     *                                    nothing changed
     */
    public function __construct(
        public bool $dryRun,
        public string $competitionId,
        public string $roundId,
        public array $rounds,
        public null|string $changedVersion = null,
    ) {
    }

    public function addedCount(): int
    {
        return array_sum(array_map(static fn (RoundPeopleOfRound $round): int => count($round->added), $this->rounds));
    }

    public function skippedCount(): int
    {
        return array_sum(array_map(static fn (RoundPeopleOfRound $round): int => count($round->skipped), $this->rounds));
    }
}
