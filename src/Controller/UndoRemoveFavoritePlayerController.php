<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Message\PutFavoritePlayerBack;
use SpeedPuzzling\Web\Services\PeopleWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Undo in the message after a player was taken out of the favourites (docs/features/undo.md). Back to the page it was tapped on:
 * its star and its lists are drawn again.
 */
final class UndoRemoveFavoritePlayerController extends AbstractController
{
    // Stateless (config/packages/csrf.php): the message stands on pages a player opens all the time
    public const string CSRF_TOKEN_ID = 'favorite_undo';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private PeopleWords $words,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/odebrat-hrace-z-oblibenych/{playerId}/zpet',
            'en' => '/en/remove-player-from-favorites/{playerId}/undo',
            'es' => '/es/eliminar-jugador-de-favoritos/{playerId}/deshacer',
            'ja' => '/ja/お気に入りから削除/{playerId}/undo',
            'fr' => '/fr/retirer-joueur-favoris/{playerId}/annuler',
            'de' => '/de/spieler-aus-favoriten-entfernen/{playerId}/rueckgaengig',
        ],
        name: 'remove_player_from_favorite_undo',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $playerId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if (
            $viewer === null
            || UndoOffer::isFor($request, $viewer->playerId) === false
            || $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false
        ) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        try {
            $this->messageBus->dispatch(new PutFavoritePlayerBack($viewer->playerId, $playerId));
        } catch (CanNotBePutBack) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $this->addFlash('success', $this->words->backInFavorites($this->words->ofPlayer($playerId, $viewer->playerId)));

        $returnUrl = ReturnUrl::tryFrom($request->request->getString('return'));

        return $returnUrl !== null
            ? $this->redirect($returnUrl->path)
            : $this->redirectToRoute('player_profile', ['playerId' => $playerId]);
    }
}
