<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Wishlist;

use SpeedPuzzling\Web\Exceptions\WishIsAnotherOne;
use SpeedPuzzling\Web\Message\RemovePuzzleFromWishList;
use SpeedPuzzling\Web\Repository\WishListItemRepository;
use SpeedPuzzling\Web\Services\RemovalWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WishlistChangeResponder;
use SpeedPuzzling\Web\Value\PuzzleToggle;
use SpeedPuzzling\Web\Value\UndoneAt;
use SpeedPuzzling\Web\Value\UndoOffer;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class RemovePuzzleFromWishListController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private WishlistChangeResponder $responder,
        readonly private RemovalWords $words,
        readonly private WishListItemRepository $wishListItemRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/odebrat-z-wish-listu/{puzzleId}',
            'en' => '/en/remove-from-wish-list/{puzzleId}',
            'es' => '/es/eliminar-de-lista-de-deseos/{puzzleId}',
            'ja' => '/ja/ウィッシュリストから削除/{puzzleId}',
            'fr' => '/fr/supprimer-de-liste-de-souhaits/{puzzleId}',
            'de' => '/de/von-wunschliste-entfernen/{puzzleId}',
        ],
        name: 'remove_puzzle_from_wish_list',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $toggle = PuzzleToggle::sentBy($request);

        if ($toggle === PuzzleToggle::Undo && UndoOffer::isFor($request, $loggedPlayer->playerId) === false) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        // Undo brings the same wish back - read before it is gone
        $wish = $toggle === PuzzleToggle::Undo ? null : $this->wishListItemRepository->findByPlayerIdAndPuzzleId($loggedPlayer->playerId, $puzzleId);
        $undo = $wish === null ? null : new UndoOffer(
            $this->generateUrl('wishlist_remove_undo', ['puzzleId' => $puzzleId]),
            $loggedPlayer->playerId,
            [
                // The switch on the puzzle page needs no "It is back"
                'toggle' => $toggle->value ?? '',
                'wishId' => $wish->id->toString(),
                'removeOnCollectionAdd' => $wish->removeOnCollectionAdd ? '1' : '0',
                'wishedAt' => $wish->addedAt->format(UndoneAt::FORMAT),
                'context' => $request->request->getString('context', 'detail'),
                'collection_id' => $request->request->getString('collection_id'),
            ],
            toggle: $toggle === PuzzleToggle::Tap ? 'wish' : null,
        );

        try {
            $this->messageBus->dispatch(new RemovePuzzleFromWishList(
                playerId: $loggedPlayer->playerId,
                puzzleId: $puzzleId,
                onlyWishId: $toggle === PuzzleToggle::Undo ? $request->request->getString('wishId') : null,
            ));
        } catch (WishIsAnotherOne) {
            // The new wish stays, and the switch is drawn on
            return $this->responder->answer($request, $loggedPlayer->playerId, $puzzleId, $this->translator->trans('removal.undo_failed'), type: 'danger');
        }

        $context = $request->request->getString('context', 'detail');

        // Check if this is a Turbo request. A page of its own ("page") goes on to the puzzle: with a stream it would stay and
        // still say that the puzzle is on the list
        if ($context !== 'page' && ($request->headers->has('Turbo-Frame') || TurboBundle::STREAM_FORMAT === $request->getPreferredFormat())) {
            return $this->responder->answer(
                $request,
                $loggedPlayer->playerId,
                $puzzleId,
                // The switch itself says that its Undo is done
                $toggle === PuzzleToggle::Undo ? null : $this->words->leftWishlist($puzzleId, wasThere: $wish !== null),
                $undo,
            );
        }

        // Non-Turbo request: redirect with flash message
        $this->addFlash('success', $this->translator->trans('wish_list.remove.success'));

        $returnUrl = ReturnUrl::tryFrom($request->request->getString('returnUrl'));

        if ($returnUrl !== null) {
            return $this->redirect($returnUrl->path);
        }

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
    }
}
