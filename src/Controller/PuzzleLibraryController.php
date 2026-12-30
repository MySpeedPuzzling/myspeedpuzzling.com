<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
use SpeedPuzzling\Web\Query\GetCollectionLibrarians;
use SpeedPuzzling\Web\Query\GetCollectionsSharedWithViewer;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Query\GetLentPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerCollectionsWithCounts;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Results\CollectionOverviewWithCount;
use SpeedPuzzling\Web\Results\LookedAfterCollection;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\SharedCollectionOverview;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionOrder;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Services\Unlisted\UnlistedPuzzlesInCollection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PuzzleLibraryController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetPlayerCollectionsWithCounts $getPlayerCollectionsWithCounts,
        readonly private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        readonly private GetWishListItems $getWishListItems,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private GetLentPuzzles $getLentPuzzles,
        readonly private GetBorrowedPuzzles $getBorrowedPuzzles,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private ClockInterface $clock,
        readonly private CollectionAccess $collectionAccess,
        readonly private GetCollectionsSharedWithViewer $getCollectionsSharedWithViewer,
        readonly private GetCollectionViewers $getCollectionViewers,
        readonly private GetCollectionLibrarians $getCollectionLibrarians,
        readonly private UnlistedPuzzlesInCollection $unlistedPuzzlesInCollection,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/knihovna-puzzli/{playerId}',
            'en' => '/en/puzzle-library/{playerId}',
            'es' => '/es/biblioteca-puzzles/{playerId}',
            'ja' => '/ja/パズルライブラリ/{playerId}',
            'fr' => '/fr/bibliotheque-puzzles/{playerId}',
            'de' => '/de/puzzle-bibliothek/{playerId}',
        ],
        name: 'puzzle_library',
    )]
    public function __invoke(string $playerId, #[CurrentUser] null|UserInterface $user): Response
    {
        try {
            $player = $this->getPlayerProfile->byId($playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.player_not_found'));

            return $this->redirectToRoute('msp_rating_ladder');
        }

        $loggedPlayerProfile = $this->retrieveLoggedUserProfile->getProfile();
        $isOwnProfile = $loggedPlayerProfile !== null && $loggedPlayerProfile->playerId === $player->playerId;

        // "My collections": public ones, all for the owner, and the ones the owner shared with this viewer
        // (CollectionAccess), in the owner's order (CollectionOrder)
        $customCollections = $this->getPlayerCollectionsWithCounts->byPlayerIdForViewer($player->playerId);
        $systemCollectionPuzzleCount = $this->getPlayerCollectionsWithCounts->countSystemCollection($player->playerId);
        $collections = [];

        foreach (CollectionOrder::withMain($customCollections) as $collection) {
            if ($collection !== null) {
                $collections[] = $collection;
            } elseif ($this->collectionAccess->canView($player->playerId, null, $player->puzzleCollectionVisibility, organizationId: null, organizationIsPublic: true)) {
                $collections[] = new CollectionOverviewWithCount(
                    collectionId: null,
                    name: $this->translator->trans('collections.system_name'),
                    description: null,
                    visibility: $player->puzzleCollectionVisibility,
                    createdAt: $this->clock->now(),
                    itemCount: $systemCollectionPuzzleCount,
                    isSystemCollection: true,
                    icon: $player->collectionIcon,
                    color: $player->collectionColor,
                );
            }
        }

        // Sharing (docs/features/collections/home-collection/sharing.md), statements only where it is used: the owner's
        // "Shared with 4" counts when a collection of theirs is shared, and on their own library the collections other
        // players shared with them (one index lookup - nothing found for nearly everybody)
        $sharedWithCounts = [];
        $sharedWithMe = [];

        if ($isOwnProfile) {
            foreach ($collections as $collection) {
                if ($collection->visibility === CollectionVisibility::Shared) {
                    $sharedWithCounts = $this->getCollectionViewers->countsByCollectionOf($player->playerId);
                    break;
                }
            }

            $sharedWithMe = $this->getCollectionsSharedWithViewer->forViewer($player->playerId);

            if ($sharedWithMe !== []) {
                $this->collectionAccess->noteSharedCollectionShown();
            }
        }

        // The organizations' collections they look after (docs/features/collections/organization-collections.md O23) - chosen for
        // one of them as well, it is listed once
        $lookedAfter = $isOwnProfile ? $this->getCollectionLibrarians->lookedAfterBy($player->playerId) : [];
        $lookedAfterIds = array_map(static fn (LookedAfterCollection $collection): string => $collection->collectionId, $lookedAfter);
        $sharedWithMe = array_values(array_filter(
            $sharedWithMe,
            static fn (SharedCollectionOverview $shared): bool => in_array($shared->collectionId, $lookedAfterIds, true) === false,
        ));

        return $this->render('puzzle_library.html.twig', [
            'lists' => $this->workingLists($player, $isOwnProfile),
            'collections' => $collections,
            'player' => $player,
            'isOwnProfile' => $isOwnProfile,
            'shared_with_counts' => $sharedWithCounts,
            'shared_with_me' => $sharedWithMe,
            'looked_after' => $lookedAfter,
            // Deleting one of these says where the puzzles only the player sees stay
            'collections_with_unlisted' => $isOwnProfile ? $this->unlistedPuzzlesInCollection->collectionsWithSome() : [],
        ]);
    }

    /**
     * The five lists every player has, as tiles above the collections: each when it is public or the viewer's own. The
     * Sell & swap list is always public.
     *
     * @return list<CollectionOverviewWithCount>
     */
    private function workingLists(PlayerProfile $player, bool $isOwnProfile): array
    {
        $lentCount = $this->getLentPuzzles->countByOwnerId($player->playerId);
        $borrowedCount = $this->getBorrowedPuzzles->countByHolderId($player->playerId);

        $lists = [
            $this->workingList(
                'lend_borrow.name',
                $player->lendBorrowListVisibility,
                $lentCount + $borrowedCount,
                isLendBorrowList: true,
                lentCount: $lentCount,
                borrowedCount: $borrowedCount,
            ),
            $this->workingList(
                'sell_swap_list.name',
                CollectionVisibility::Public,
                $this->getSellSwapListItems->countByPlayerId($player->playerId),
                isSellSwapList: true,
            ),
            $this->workingList(
                'wish_list.name',
                $player->wishListVisibility,
                $this->getWishListItems->countByPlayerId($player->playerId),
                isWishList: true,
            ),
            $this->workingList(
                'solved_puzzles.name',
                $player->solvedPuzzlesVisibility,
                $this->getPlayerSolvedPuzzles->countByPlayerId($player->playerId),
                isSolvedPuzzles: true,
            ),
            $this->workingList(
                'unsolved_puzzles.name',
                $player->unsolvedPuzzlesVisibility,
                $this->getUnsolvedPuzzles->countByPlayerId($player->playerId)
                    + $this->getBorrowedPuzzles->countUnsolvedByHolderId($player->playerId),
                isUnsolvedPuzzles: true,
            ),
        ];

        return array_values(array_filter(
            $lists,
            static fn (CollectionOverviewWithCount $list): bool => $isOwnProfile || $list->isPublic(),
        ));
    }

    private function workingList(
        string $name,
        CollectionVisibility $visibility,
        int $itemCount,
        bool $isUnsolvedPuzzles = false,
        bool $isWishList = false,
        bool $isSellSwapList = false,
        bool $isLendBorrowList = false,
        bool $isSolvedPuzzles = false,
        int $lentCount = 0,
        int $borrowedCount = 0,
    ): CollectionOverviewWithCount {
        return new CollectionOverviewWithCount(
            collectionId: null,
            name: $this->translator->trans($name),
            description: null,
            visibility: $visibility,
            createdAt: $this->clock->now(),
            itemCount: $itemCount,
            isSystemCollection: false,
            isUnsolvedPuzzles: $isUnsolvedPuzzles,
            isWishList: $isWishList,
            isSellSwapList: $isSellSwapList,
            isLendBorrowList: $isLendBorrowList,
            isSolvedPuzzles: $isSolvedPuzzles,
            lentCount: $lentCount,
            borrowedCount: $borrowedCount,
        );
    }
}
