<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Wishlist;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\ResolveWishlistAvailability;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class WishListDetailController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetWishListItems $getWishListItems,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        readonly private ResolveListEstimates $resolveListEstimates,
        readonly private ResolveWishlistAvailability $resolveWishlistAvailability,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/wish-list/{playerId}',
            'en' => '/en/wish-list/{playerId}',
            'es' => '/es/lista-de-deseos/{playerId}',
            'ja' => '/ja/ウィッシュリスト/{playerId}',
            'fr' => '/fr/liste-de-souhaits/{playerId}',
            'de' => '/de/wunschliste/{playerId}',
        ],
        name: 'wish_list_detail',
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
        $visibility = $player->wishListVisibility;
        $collectionName = $this->translator->trans('wish_list.name');

        // Check visibility permissions
        if ($visibility !== CollectionVisibility::Public && $playerId !== $loggedPlayerProfile?->playerId) {
            return $this->render('wishlist/private.html.twig', [
                'player' => $player,
                'collectionName' => $collectionName,
            ]);
        }

        $items = $this->getWishListItems->byPlayerId($player->playerId);
        $puzzleIds = array_column($items, 'puzzleId');
        $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayerProfile?->playerId);

        $collectionOverview = new CollectionOverview(
            playerId: $playerId,
            collectionId: null,
            name: $collectionName,
            // It says "you": the owner's page only
            description: $playerId === $loggedPlayerProfile?->playerId ? $this->translator->trans('wish_list.description') : null,
            visibility: $visibility,
        );

        return $this->render('wishlist/detail.html.twig', [
            'collection' => $collectionOverview,
            'items' => $items,
            'player' => $player,
            'puzzle_statuses' => $puzzleStatuses,
            ...$this->resolvePuzzleListInsights->forRows($loggedPlayerProfile, $puzzleIds)->templateParameters(),
            // The viewer's own time on each puzzle - null while Insights are hidden from them (docs/features/insights/estimates.md)
            'estimates' => $this->resolveListEstimates->forViewer($loggedPlayerProfile, $puzzleIds),
            // Marketplace offers for everybody, favorites who could lend them for the owner (docs/features/wishlist-availability.md)
            'wishlist_availability' => $this->resolveWishlistAvailability->forViewer($loggedPlayerProfile, $player->playerId, $puzzleIds, $puzzleStatuses),
        ]);
    }
}
