<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\BorrowAskSkipReason;

/**
 * The ask-to-borrow sheet (BorrowAskSheetBuilder, docs/features/wishlist-availability.md): one group per person who
 * owns any of the picked puzzles - filled by the suggested plan, the others empty until a puzzle is moved there - and the
 * picked puzzles nobody can be asked for, with why. A puzzle no person can lend goes to an organization the asker follows that has
 * it (docs/features/collections/organization-collections.md O31); without one the sheet knows nothing of organizations.
 */
final readonly class BorrowAskSheet
{
    /**
     * @param array<string, BorrowCandidate> $owners owner id => who (any of their candidates)
     * @param array<string, list<string>> $puzzlesByOwner owner id => puzzle ids, plan order first, every owner present
     * @param array<string, list<string>> $ownersByPuzzle puzzle id => owner ids who could lend it
     * @param array<string, WishedPuzzleOverview> $puzzles puzzle id => what is shown of it
     * @param array<string, BorrowAskSkipReason> $notAskable puzzle id => why it cannot be asked for
     * @param array<string, list<string>> $puzzlesByOrganization organization id => puzzle ids, plan order first, every organization present
     * @param array<string, array<string, OrganizationBorrowCandidate>> $organizationsByPuzzle puzzle id => organization id => what
     *     it could lend; only puzzles no person can lend
     */
    public function __construct(
        public array $owners,
        public array $puzzlesByOwner,
        public array $ownersByPuzzle,
        public array $puzzles,
        public array $notAskable,
        public bool $truncated,
        public array $puzzlesByOrganization = [],
        public array $organizationsByPuzzle = [],
    ) {
    }

    public function askedPuzzleCount(): int
    {
        return array_sum(array_map(count(...), [...array_values($this->puzzlesByOwner), ...array_values($this->puzzlesByOrganization)]));
    }

    /**
     * People and organizations: each gets one request
     */
    public function askedPeopleCount(): int
    {
        return count(array_filter([...array_values($this->puzzlesByOwner), ...array_values($this->puzzlesByOrganization)], static fn (array $puzzleIds): bool => $puzzleIds !== []));
    }

    public function organizationName(string $organizationId): string
    {
        foreach ($this->organizationsByPuzzle as $organizations) {
            if (isset($organizations[$organizationId])) {
                return $organizations[$organizationId]->organizationName;
            }
        }

        return '';
    }

    /**
     * Whether librarians read what is asked of this organization, for any puzzle that is or could be moved there: the sentence
     * in its group stands before a puzzle moves
     */
    public function isReadByLibrarians(string $organizationId): bool
    {
        return array_any(
            $this->organizationsByPuzzle,
            static fn (array $organizations): bool => isset($organizations[$organizationId]) && $organizations[$organizationId]->isReadByLibrarians(),
        );
    }
}
