<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\ProposedFieldValue;

/**
 * What one pending change request proposes for one field (PendingProposalLocks).
 */
readonly final class PendingFieldProposal
{
    /**
     * @param null|string $playerId the player who suggested it - only to offer them "Take it back", never shown; null for
     *                              one the internal API or the image pipeline filed
     */
    public function __construct(
        public string $changeRequestId,
        public null|string $playerId,
        public ProposedFieldValue $value,
    ) {
    }
}
