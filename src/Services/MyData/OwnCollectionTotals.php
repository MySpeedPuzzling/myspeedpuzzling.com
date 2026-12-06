<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MyData;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetCollectionItemCustomValues;
use SpeedPuzzling\Web\Query\GetMyCollectionTotals;
use SpeedPuzzling\Web\Results\MyData\MyCollectionTotalsStrip;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\StandardCustomField;

/**
 * The totals strip of My data's Puzzles tab (docs/features/collections/home-collection/README.md "Owner tools"):
 * puzzles, copies, pieces, solved, the unsolved pile - and, read through the viewer-bound reader, how many puzzles have
 * missing pieces and the sum of "Price paid", when the player has those fields. Two statements.
 *
 * **Whose: the signed-in player's, resolved here** - no player id to pass. A failing read never breaks the page:
 * no strip then.
 */
readonly final class OwnCollectionTotals
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetMyCollectionTotals $getMyCollectionTotals,
        private GetCollectionItemCustomValues $getCollectionItemCustomValues,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param null|string $collectionId one collection (Collection::SYSTEM_ID = the main one), null = all
     */
    public function ofSignedInViewer(null|string $collectionId): null|MyCollectionTotalsStrip
    {
        try {
            $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

            if ($viewerId === null) {
                return null;
            }

            $totals = $this->getMyCollectionTotals->ofPlayer($viewerId, $collectionId);

            if ($totals->puzzles === 0) {
                return new MyCollectionTotalsStrip($totals);
            }

            $sums = $this->getCollectionItemCustomValues->numberTotalsOfViewer(
                [StandardCustomField::MissingPieces->value, StandardCustomField::PricePaid->value],
                $viewerId,
                $collectionId,
            );

            return new MyCollectionTotalsStrip(
                totals: $totals,
                withMissingPieces: $sums[StandardCustomField::MissingPieces->value]['positive'] ?? null,
                pricePaid: $sums[StandardCustomField::PricePaid->value]['sum'] ?? null,
            );
        } catch (\Throwable $exception) {
            $this->logger->warning('The totals of My data could not be read - the page is shown without them', [
                'exception' => $exception,
            ]);

            return null;
        }
    }
}
