<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Services\MultiscanEligibility;

/**
 * @see MultiscanEligibility
 */
readonly final class MultiscanEligibilityReport
{
    /**
     * @param list<string> $eligible Puzzle ids the action applies to, in tray order
     * @param array<string, string> $skipped puzzleId => reason key (`multiscan.reason.<key>`)
     * @param array<string, string> $counterpartyNames puzzleId => name of the person on the other side of an open lend (for reasons and the recap)
     * @param array<string, string> $lentPuzzleIds puzzleId => lent_puzzle id, for the Return action
     * @param array<string, string> $sources Move: puzzleId => the collection it leaves (an id or Collection::SYSTEM_ID)
     * @param array<string, list<string>> $sourceOptions Move: puzzleId => the collections to choose from, for a puzzle
     *                                                    held by several (reason `pick_source`)
     */
    public function __construct(
        public array $eligible,
        public array $skipped,
        public array $counterpartyNames,
        public array $lentPuzzleIds,
        public array $sources = [],
        public array $sourceOptions = [],
    ) {
    }

    public static function none(): self
    {
        return new self([], [], [], []);
    }

    /**
     * Skipped because they already are where the action would put them - quiet, counted in the recap.
     *
     * @return array<string, string> puzzleId => reason
     */
    public function alreadyDone(): array
    {
        return array_filter($this->skipped, static fn (string $reason): bool => MultiscanEligibility::isAlreadyDone($reason));
    }

    /**
     * Skipped for a reason the player should see before the action goes ahead for the rest.
     *
     * @return array<string, string> puzzleId => reason
     */
    public function blocked(): array
    {
        return array_filter($this->skipped, static fn (string $reason): bool => !MultiscanEligibility::isAlreadyDone($reason));
    }

    public function isEligible(string $puzzleId): bool
    {
        return in_array($puzzleId, $this->eligible, true);
    }

    public function reasonFor(string $puzzleId): null|string
    {
        return $this->skipped[$puzzleId] ?? null;
    }
}
