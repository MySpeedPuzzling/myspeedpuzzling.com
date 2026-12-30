<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Somebody without an account asked an organization to take their name off its history of loans
 * (docs/features/collections/organization-collections.md O28). There is no way back.
 */
readonly final class RemoveBorrowerFromHistory
{
    public function __construct(
        public string $organizationId,
        public string $playerId,
        /** As it was typed */
        public string $borrowerName,
    ) {
    }
}
