<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Wishlist;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\ResolveWishlistRows;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WishlistWindow;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class WishListDetailController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private WishlistWindow $wishlistWindow,
        readonly private ResolveWishlistRows $resolveWishlistRows,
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
    public function __invoke(Request $request, string $playerId): Response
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

        $rows = $this->wishlistWindow->rowsOf($player->playerId, $player->playerId === $loggedPlayerProfile?->playerId, $request);

        return $this->render('wishlist/detail.html.twig', [
            ...$this->resolveWishlistRows->templateParameters($player, $loggedPlayerProfile, $rows->items, $rows->listedIds),
            ...$rows->templateParameters(),
        ], $rows->answer());
    }
}
