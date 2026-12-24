<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SellSwap;

use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\PreviouslyOwned\SaleAtHome;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MarkAsSoldToPlayerController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PlayerRepository $playerRepository,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/prodat-vymenit/{itemId}/prodano-hraci/{buyerPlayerId}',
            'en' => '/en/sell-swap/{itemId}/mark-sold-to-player/{buyerPlayerId}',
            'es' => '/es/vender-intercambiar/{itemId}/vendido-a/{buyerPlayerId}',
            'ja' => '/ja/sell-swap/{itemId}/mark-sold-to-player/{buyerPlayerId}',
            'fr' => '/fr/vendre-echanger/{itemId}/vendu-a/{buyerPlayerId}',
            'de' => '/de/verkaufen-tauschen/{itemId}/verkauft-an/{buyerPlayerId}',
        ],
        name: 'sellswap_mark_sold_to_player',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $itemId,
        string $buyerPlayerId,
    ): Response {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $buyer = $this->playerRepository->get($buyerPlayerId);

        try {
            $envelope = $this->messageBus->dispatch(new MarkPuzzleAsSoldOrSwapped(
                sellSwapListItemId: $itemId,
                playerId: $loggedPlayer->playerId,
                buyerInput: '#' . $buyer->code,
            ));
        } catch (SellSwapListItemNotFound) {
            // The listing was already sold, swapped or removed elsewhere.
            $this->addFlash('warning', $this->translator->trans('sell_swap_list.listing_unavailable'));

            return $this->redirectToRoute('sell_swap_list_detail', ['playerId' => $loggedPlayer->playerId]);
        }

        // The sold dialog's defaults: one copy less, or the last copy into "Previously owned"
        $atHome = $envelope->last(HandledStamp::class)?->getResult();
        $outcome = $atHome instanceof SaleAtHome ? $atHome : new SaleAtHome(SaleAtHome::NOT_OWNED);
        $this->addFlash('success', $this->translator->trans('previously_owned.sold.' . $outcome->outcome, ['%count%' => $outcome->copiesLeft]));

        $referer = $request->headers->get('referer');
        if ($referer !== null && $referer !== '') {
            return $this->redirect($referer);
        }

        return $this->redirectToRoute('sell_swap_list_detail', ['playerId' => $loggedPlayer->playerId]);
    }
}
