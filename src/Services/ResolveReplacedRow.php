<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Results\BorrowedPuzzleOverview;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\LentPuzzleOverview;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\SellSwapListItemOverview;
use SpeedPuzzling\Web\Results\SolvedPuzzleOverview;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use SpeedPuzzling\Web\Value\OfferRowValues;

/**
 * What one row of the signed-in player's own list says beside its puzzle, when an action on it answers with the row again
 * (templates/_library_item_stream.html.twig, sell-swap/_item_stream.html.twig). The page gives all of it to all its rows; the
 * stream has only the puzzle. Everything comes from the services the pages ask, so the row is the one a reload would show and
 * knows no more than that (ReplacedRowTest).
 */
readonly final class ResolveReplacedRow
{
    /** Of what a collection's page is given (ResolveCollectionRows), the part its rows read and a stream has not */
    private const array OF_A_COLLECTION = [
        'collection', 'my_times', 'practice_times', 'estimates', 'wishlist_availability', 'who_added',
        'puzzle_insights', 'insights_with_difficulty', 'my_best_times', 'viewer_statuses',
    ];

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private OpenCollection $openCollection,
        private ResolveCollectionRows $resolveCollectionRows,
        private GetCollectionItems $getCollectionItems,
        private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        private ResolveListEstimates $resolveListEstimates,
    ) {
    }

    /**
     * @param string $page The row's page_context
     * @param null|string $collectionId The collection on the screen, as the form sent it
     * @return array<string, mixed> variables of the row's template
     */
    public function templateParameters(
        string $page,
        CollectionItemOverview|UnsolvedPuzzleItem|SolvedPuzzleOverview|LentPuzzleOverview|BorrowedPuzzleOverview|SellSwapListItemOverview $item,
        null|string $collectionId = null,
    ): array {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $puzzleIds = [$item->puzzleId];

        if ($page === 'collection' && $viewer !== null && $item instanceof CollectionItemOverview) {
            $ofCollection = $this->ofCollection($viewer, $item, $collectionId === Collection::SYSTEM_ID ? null : $collectionId);

            if ($ofCollection !== null) {
                return $ofCollection;
            }
        }

        if ($page === 'sell-swap' && $item instanceof SellSwapListItemOverview) {
            // Of a whole box all the puzzles it shows, as the page asks them
            return $this->resolvePuzzleListInsights->forViewer($viewer, OfferRowValues::puzzleIds($item))->templateParameters();
        }

        $isMember = $viewer?->activeMembership === true;

        return [
            ...$this->resolvePuzzleListInsights->forRows($viewer, $puzzleIds)->templateParameters(),
            ...match ($page) {
                'unsolved' => ['selectable' => $isMember, 'estimates' => $this->resolveListEstimates->forViewer($viewer, $puzzleIds)],
                'lend-borrow-lent', 'lend-borrow-borrowed' => ['selectable' => $isMember],
                default => [],
            },
        ];
    }

    /**
     * @return null|array<string, mixed> null = not a list of the viewer's own
     */
    private function ofCollection(PlayerProfile $viewer, CollectionItemOverview $item, null|string $collectionId): null|array
    {
        $opened = $this->openCollection->forAnswer($collectionId, $viewer->playerId);

        if ($opened === null || $opened->isOwn() === false) {
            return null;
        }

        $type = $opened->collection->type;
        // Two things hang on the whole list: a Practice list without a single solve says nothing of attempts, and a player without
        // a membership ticks rows only where a favorite has one of the puzzles. Whether the box is complete says the page's script
        // (collection_filter_controller.js syncBoxes()), before the row is painted
        $hangsOnTheList = $type?->showsPractice() === true || ($type?->countsAsWished() === true && $viewer->activeMembership === false);
        $facts = $this->resolveCollectionRows->facts(
            $opened,
            $hangsOnTheList ? $this->getCollectionItems->puzzleIdsOf($collectionId, $viewer->playerId) : [$item->puzzleId],
        );
        $ofThePage = $this->resolveCollectionRows->templateParameters($opened, $facts, [$item], eventCollectionId: null);

        // What is absent stays absent: the row draws "My times" as soon as it is given any
        return [...array_intersect_key($ofThePage, array_flip(self::OF_A_COLLECTION)), 'selectable' => $ofThePage['can_tick']];
    }
}
