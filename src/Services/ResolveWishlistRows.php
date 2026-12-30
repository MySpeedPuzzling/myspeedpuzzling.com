<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Results\CollectionRowFacts;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\WishListItemOverview;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Everything the rows of the wishlist need (templates/wishlist/_rows.html.twig), for the page and for some of its rows asked for later:
 * a row says the same whichever of the two brings it
 */
readonly final class ResolveWishlistRows
{
    public function __construct(
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        private ResolveListEstimates $resolveListEstimates,
        private ResolveWishlistAvailability $resolveWishlistAvailability,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The list as data, told to its owner
     *
     * @param list<string> $listedIds
     */
    public function ownersFacts(PlayerProfile $owner, array $listedIds): CollectionRowFacts
    {
        $statuses = $this->getUserPuzzleStatuses->byPlayerId($owner->playerId);

        return CollectionRowFacts::ofOwnList($statuses, $this->resolveWishlistAvailability->forViewer($owner, $owner->playerId, $listedIds, $statuses));
    }

    /**
     * @param array<WishListItemOverview> $items The rows to draw
     * @param list<string> $listedIds The whole list, also when these are only some of its rows: who is best asked for what, and
     *     whether there is somebody to ask at all, says the whole list
     * @return array<string, mixed>
     */
    public function templateParameters(PlayerProfile $owner, null|PlayerProfile $viewer, array $items, array $listedIds): array
    {
        $isOwn = $viewer?->playerId === $owner->playerId;
        $puzzleIds = array_values(array_column($items, 'puzzleId'));
        // The viewer's own lists: their heart, tick and loans
        $statuses = $this->getUserPuzzleStatuses->byPlayerId($viewer?->playerId);
        $availability = $this->resolveWishlistAvailability->forViewer($viewer, $owner->playerId, $listedIds, $statuses);
        // Members tick rows on their own page. Asking favorites and clubs to lend is free: the owner of the list ticks puzzles even without a
        // membership, with "Ask to borrow" as the only action then (docs/features/wishlist-availability.md)
        $canSelect = $isOwn && $viewer->activeMembership;
        $canAsk = $availability->isOwnList && ($availability->owners !== [] || $availability->organizations !== []);

        return [
            'collection' => new CollectionOverview(
                playerId: $owner->playerId,
                collectionId: null,
                name: $this->translator->trans('wish_list.name'),
                // It says "you": the owner's page only
                description: $isOwn ? $this->translator->trans('wish_list.description') : null,
                visibility: $owner->wishListVisibility,
            ),
            'items' => $items,
            'player' => $owner,
            'isOwnProfile' => $isOwn,
            'can_select' => $canSelect,
            'can_ask' => $canAsk,
            'can_tick' => $canSelect || $canAsk,
            'puzzle_statuses' => $statuses,
            ...$this->resolvePuzzleListInsights->forRows($viewer, $puzzleIds)->templateParameters(),
            // The viewer's own time on each puzzle - null while Insights are hidden from them (docs/features/insights/estimates.md)
            'estimates' => $this->resolveListEstimates->forViewer($viewer, $puzzleIds),
            // Marketplace offers for everybody, favorites who could lend them for the owner (docs/features/wishlist-availability.md)
            'wishlist_availability' => $availability,
        ];
    }
}
