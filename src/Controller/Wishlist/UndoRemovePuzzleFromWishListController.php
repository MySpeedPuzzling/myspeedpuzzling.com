<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Wishlist;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PutWishBack;
use SpeedPuzzling\Web\Services\RemovalWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\WishlistChangeResponder;
use SpeedPuzzling\Web\Value\PuzzleToggle;
use SpeedPuzzling\Web\Value\UndoneAt;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Undo in the message after a puzzle left the wishlist (docs/features/undo.md).
 */
final class UndoRemovePuzzleFromWishListController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private MessageBusInterface $messageBus,
        readonly private RemovalWords $words,
        readonly private WishlistChangeResponder $responder,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/odebrat-z-wish-listu/{puzzleId}/zpet',
            'en' => '/en/remove-from-wish-list/{puzzleId}/undo',
            'es' => '/es/eliminar-de-lista-de-deseos/{puzzleId}/deshacer',
            'ja' => '/ja/ウィッシュリストから削除/{puzzleId}/undo',
            'fr' => '/fr/supprimer-de-liste-de-souhaits/{puzzleId}/annuler',
            'de' => '/de/von-wunschliste-entfernen/{puzzleId}/rueckgaengig',
        ],
        name: 'wishlist_remove_undo',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $this->secretPuzzleAccess->assertWritableByViewer($puzzleId);

        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        if (UndoOffer::isFor($request, $player->playerId) === false) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $this->messageBus->dispatch(new PutWishBack(
            playerId: $player->playerId,
            puzzleId: $puzzleId,
            wishListItemId: $request->request->getString('wishId'),
            removeOnCollectionAdd: $request->request->getBoolean('removeOnCollectionAdd'),
            wishedAt: UndoneAt::tryFrom($request->request->getString('wishedAt')) ?? $this->clock->now(),
        ));

        return $this->responder->answer(
            $request,
            $player->playerId,
            $puzzleId,
            // The switch itself says it
            PuzzleToggle::sentBy($request) === PuzzleToggle::Tap ? null : $this->words->backOnWishlist($puzzleId),
        );
    }
}
