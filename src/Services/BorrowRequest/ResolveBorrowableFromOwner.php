<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\BorrowRequest;

use SpeedPuzzling\Web\Query\GetBorrowCandidates;
use SpeedPuzzling\Web\Query\GetBorrowRequests;
use SpeedPuzzling\Web\Results\BorrowableFromOwner;
use SpeedPuzzling\Web\Results\PlayerProfile;

/**
 * "Ask to borrow" on the cards of a favorite's collection page (docs/features/wishlist-availability.md "From a
 * favorite's collection"). Two statements for a favorite's page, none for anybody else's.
 */
readonly final class ResolveBorrowableFromOwner
{
    public function __construct(
        private GetBorrowCandidates $getBorrowCandidates,
        private GetBorrowRequests $getBorrowRequests,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     */
    public function forViewer(null|PlayerProfile $viewer, string $ownerId, array $puzzleIds): null|BorrowableFromOwner
    {
        if ($viewer === null || $puzzleIds === [] || $viewer->playerId === $ownerId || in_array($ownerId, $viewer->favoritePlayers, true) === false) {
            return null;
        }

        $askable = [];

        foreach ($this->getBorrowCandidates->fromOwners($viewer->playerId, [$ownerId], $puzzleIds) as $candidate) {
            // Lent out: the card says so already
            if ($candidate->lentOut === false) {
                $askable[$candidate->puzzleId] = true;
            }
        }

        $asked = [];

        foreach ($this->getBorrowRequests->openOfAsker($viewer->playerId, $puzzleIds) as $puzzleId => $asks) {
            foreach ($asks as $ask) {
                if ($ask->ownerId === $ownerId) {
                    $asked[$puzzleId] ??= $ask;
                }
            }
        }

        return new BorrowableFromOwner($ownerId, $askable, $asked);
    }
}
