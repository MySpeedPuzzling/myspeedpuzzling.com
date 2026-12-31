<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Wishlist;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Services\OpenLibraryList;
use SpeedPuzzling\Web\Services\ResolveWishlistRows;
use SpeedPuzzling\Web\Services\WishlistWindow;
use SpeedPuzzling\Web\Value\LibraryList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class WishListDetailController extends AbstractController
{
    public function __construct(
        readonly private OpenLibraryList $openLibraryList,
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
            $opened = $this->openLibraryList->of(LibraryList::Wishlist, $playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.player_not_found'));
            return $this->redirectToRoute('msp_rating_ladder');
        }

        if ($opened->mayBeSeen === false) {
            return $this->render('wishlist/private.html.twig', [
                'player' => $opened->owner,
                'collectionName' => $this->translator->trans('wish_list.name'),
            ]);
        }

        $rows = $this->wishlistWindow->rowsOf($opened, $request);

        return $this->render('wishlist/detail.html.twig', [
            ...$this->resolveWishlistRows->templateParameters($opened, $rows->items, $rows->listedIds),
            ...$rows->templateParameters(),
        ], $rows->answer());
    }
}
