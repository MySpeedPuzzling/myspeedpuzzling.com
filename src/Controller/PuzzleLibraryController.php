<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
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
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionVisibility;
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
            $this->addFlash('primary', $this->translator->trans('flashes.player_not_found'));

            return $this->redirectToRoute('msp_rating_ladder');
        }

        $loggedPlayerProfile = $this->retrieveLoggedUserProfile->getProfile();
        $isOwnProfile = $loggedPlayerProfile !== null && $loggedPlayerProfile->playerId === $player->playerId;

        // Public ones, all for the owner, and the ones the owner shared with this viewer (CollectionAccess)
        $collections = $this->getPlayerCollectionsWithCounts->byPlayerIdForViewer($player->playerId);
        $systemCollectionPuzzleCount = $this->getPlayerCollectionsWithCounts->countSystemCollection($player->playerId);
        $unsolvedPuzzlesCount = $this->getUnsolvedPuzzles->countByPlayerId($player->playerId)
            + $this->getBorrowedPuzzles->countUnsolvedByHolderId($player->playerId);
        $wishListCount = $this->getWishListItems->countByPlayerId($player->playerId);
        $sellSwapListCount = $this->getSellSwapListItems->countByPlayerId($player->playerId);
        $solvedPuzzlesCount = $this->getPlayerSolvedPuzzles->countByPlayerId($player->playerId);

        // Add system collection if public, own profile, or shared with this viewer
        if ($this->collectionAccess->canView($player->playerId, null, $player->puzzleCollectionVisibility)) {
            array_unshift($collections, new CollectionOverviewWithCount(
                collectionId: null,
                name: $this->translator->trans('collections.system_name'),
                description: null,
                visibility: $player->puzzleCollectionVisibility,
                createdAt: $this->clock->now(),
                itemCount: $systemCollectionPuzzleCount,
                isSystemCollection: true,
                icon: $player->collectionIcon,
                color: $player->collectionColor,
            ));
        }

        // Add unsolved puzzles (before system collection) if public or own profile
        if ($player->unsolvedPuzzlesVisibility === CollectionVisibility::Public || $isOwnProfile === true) {
            array_unshift($collections, new CollectionOverviewWithCount(
                collectionId: null,
                name: $this->translator->trans('unsolved_puzzles.name'),
                description: $this->translator->trans('unsolved_puzzles.description'),
                visibility: $player->unsolvedPuzzlesVisibility,
                createdAt: $this->clock->now(),
                itemCount: $unsolvedPuzzlesCount,
                isSystemCollection: false,
                isUnsolvedPuzzles: true,
            ));
        }


        // Add solved puzzles list if public or own profile
        if ($player->solvedPuzzlesVisibility === CollectionVisibility::Public || $isOwnProfile === true) {
            array_unshift($collections, new CollectionOverviewWithCount(
                collectionId: null,
                name: $this->translator->trans('solved_puzzles.name'),
                description: $this->translator->trans('solved_puzzles.description'),
                visibility: $player->solvedPuzzlesVisibility,
                createdAt: $this->clock->now(),
                itemCount: $solvedPuzzlesCount,
                isSystemCollection: false,
                isUnsolvedPuzzles: false,
                isWishList: false,
                isSellSwapList: false,
                isLendBorrowList: false,
                isSolvedPuzzles: true,
            ));
        }

        // Add wish list FIRST (before all other collections) if public or own profile
        if ($player->wishListVisibility === CollectionVisibility::Public || $isOwnProfile === true) {
            array_unshift($collections, new CollectionOverviewWithCount(
                collectionId: null,
                name: $this->translator->trans('wish_list.name'),
                description: $this->translator->trans('wish_list.description'),
                visibility: $player->wishListVisibility,
                createdAt: $this->clock->now(),
                itemCount: $wishListCount,
                isSystemCollection: false,
                isUnsolvedPuzzles: false,
                isWishList: true,
            ));
        }

        // Add sell/swap list (always public, visible to everyone)
        array_unshift($collections, new CollectionOverviewWithCount(
            collectionId: null,
            name: $this->translator->trans('sell_swap_list.name'),
            description: $this->translator->trans('sell_swap_list.description'),
            visibility: CollectionVisibility::Public,
            createdAt: $this->clock->now(),
            itemCount: $sellSwapListCount,
            isSystemCollection: false,
            isUnsolvedPuzzles: false,
            isWishList: false,
            isSellSwapList: true,
        ));

        // Add lend/borrow list
        $lentCount = $this->getLentPuzzles->countByOwnerId($player->playerId);
        $borrowedCount = $this->getBorrowedPuzzles->countByHolderId($player->playerId);
        $totalLendBorrowCount = $lentCount + $borrowedCount;

        // Show lend/borrow list if:
        // - It's the player's own profile (always show, with members badge if no membership)
        // - OR it's public and visibility allows it
        $showLendBorrowList = match (true) {
            $isOwnProfile => true,
            $player->lendBorrowListVisibility === CollectionVisibility::Public => true,
            default => false,
        };

        if ($showLendBorrowList) {
            array_unshift($collections, new CollectionOverviewWithCount(
                collectionId: null,
                name: $this->translator->trans('lend_borrow.name'),
                description: $this->translator->trans('lend_borrow.description'),
                visibility: $player->lendBorrowListVisibility,
                createdAt: $this->clock->now(),
                itemCount: $totalLendBorrowCount,
                isSystemCollection: false,
                isUnsolvedPuzzles: false,
                isWishList: false,
                isSellSwapList: false,
                isLendBorrowList: true,
                lentCount: $lentCount,
                borrowedCount: $borrowedCount,
            ));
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

        return $this->render('puzzle_library.html.twig', [
            'collections' => $collections,
            'player' => $player,
            'isOwnProfile' => $isOwnProfile,
            'shared_with_counts' => $sharedWithCounts,
            'shared_with_me' => $sharedWithMe,
        ]);
    }
}
