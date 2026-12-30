<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OrganizationLending;

use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;

/**
 * The page "Lending" of an organization, in its order: what nobody answered yet (a row per request, the longest waiting
 * first), what was promised and not handed over (a row per puzzle, the latest yes first), what was answered lately.
 */
final readonly class OrganizationAsks
{
    /**
     * @param list<non-empty-list<OrganizationAsk>> $toAnswer the waiting puzzles of a request
     * @param list<OrganizationAsk> $toHandOver
     * @param list<OrganizationAsk> $answeredLately
     */
    private function __construct(
        public array $toAnswer,
        public array $toHandOver,
        public array $answeredLately,
    ) {
    }

    /**
     * @param list<OrganizationAsk> $asks in the order of GetOrganizationAsks
     */
    public static function of(array $asks): self
    {
        $toAnswer = [];
        $toHandOver = [];
        $answeredLately = [];

        foreach ($asks as $ask) {
            match ($ask->status) {
                BorrowRequestItemStatus::Waiting => $toAnswer[$ask->requestId][] = $ask,
                BorrowRequestItemStatus::Yes => $toHandOver[] = $ask,
                default => $answeredLately[] = $ask,
            };
        }

        // The puzzles of a request go by name, a secret one last: its place would tell where its name stands
        foreach ($toAnswer as &$waiting) {
            usort($waiting, static fn (OrganizationAsk $a, OrganizationAsk $b): int => ($a->puzzleName === null) <=> ($b->puzzleName === null));
        }

        unset($waiting);

        return new self(array_values($toAnswer), $toHandOver, $answeredLately);
    }

    public function isEmpty(): bool
    {
        return $this->toAnswer === [] && $this->toHandOver === [] && $this->answeredLately === [];
    }
}
