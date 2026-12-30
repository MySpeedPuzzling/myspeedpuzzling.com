<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * An organization the asker may ask to lend one puzzle (GetBorrowCandidates::fromOrganizations(),
 * docs/features/collections/organization-collections.md O14). Lent out = the club lent it right now: never asked for.
 */
final readonly class OrganizationBorrowCandidate
{
    /**
     * @param non-empty-list<string> $collectionIds the collections of the organization that hold it and that the asker may see, in the
     *     order of its page
     * @param list<string> $librariansRead those of them whose librarians read a request beside the team (O30)
     */
    public function __construct(
        public string $puzzleId,
        public string $organizationId,
        public string $organizationName,
        public bool $lentOut,
        public array $collectionIds,
        public array $librariansRead = [],
    ) {
    }

    /**
     * The collection it is asked from: the first, as the wishlist and the sheet name one
     */
    public function askedFrom(): string
    {
        return $this->collectionIds[0];
    }

    public function isReadByLibrarians(): bool
    {
        return in_array($this->askedFrom(), $this->librariansRead, true);
    }
}
