<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\UuidInterface;

/**
 * One puzzle that changed hands, as LendingTransfersCompleted tells it.
 */
readonly final class LendingTransfer
{
    public function __construct(
        public UuidInterface $transferId,
        public UuidInterface $puzzleId,
        public TransferType $transferType,
        public UuidInterface $actingPlayerId,
        public null|UuidInterface $fromPlayerId = null,
        public null|UuidInterface $toPlayerId = null,
        public null|UuidInterface $ownerPlayerId = null,
        // A loan of an organization's puzzle (docs/features/collections/organization-collections.md O7)
        public null|UuidInterface $organizationId = null,
    ) {
    }
}
