<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component\Collections;

use SpeedPuzzling\Web\Query\GetPuzzlesNeedingImprovement;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\HintType;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * "N puzzles in your collection have no barcode yet - scan them" on the player's own puzzle library
 * (docs/features/puzzles-needing-improvement.md "Scan the barcodes of your puzzles"). Links to the improvement list
 * filtered to the player's collections and missing EANs, where every row has "Scan barcode". Dismissed for good
 * (HintType::CollectionBarcodes). One statement (the dismissal is part of the count), nothing for guests - the page only
 * renders it for the owner.
 */
#[AsTwigComponent]
final class BarcodesHint
{
    private null|int $count = null;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzlesNeedingImprovement $getPuzzlesNeedingImprovement,
    ) {
    }

    public function getCount(): int
    {
        if ($this->count !== null) {
            return $this->count;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $profile->emailNeedsAttention()) {
            return $this->count = 0;
        }

        return $this->count = $this->getPuzzlesNeedingImprovement->countBarcodesToScanInCollections($profile->playerId, HintType::CollectionBarcodes);
    }

    public function isShown(): bool
    {
        return $this->getCount() > 0;
    }
}
