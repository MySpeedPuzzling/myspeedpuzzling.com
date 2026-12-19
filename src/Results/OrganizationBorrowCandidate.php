<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * An organization the asker may ask to lend one puzzle (GetBorrowCandidates::fromOrganizations(),
 * docs/features/collections/organization-collections.md O14). Lent out = the club lent it right now: never asked for.
 */
final readonly class OrganizationBorrowCandidate
{
    public function __construct(
        public string $puzzleId,
        public string $organizationId,
        public string $organizationName,
        public bool $lentOut,
    ) {
    }
}
