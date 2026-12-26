<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Exceptions\CanNotFavoriteYourself;
use SpeedPuzzling\Web\Exceptions\PlayerIsAlreadyInFavorites;
use SpeedPuzzling\Web\Exceptions\PlayerIsNotInFavorites;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\AddPlayerToFavorites;
use SpeedPuzzling\Web\Message\RemovePlayerFromFavorites;
use SpeedPuzzling\Web\Services\PeopleWhoComeBack;
use SpeedPuzzling\Web\Services\PeopleWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ToggleFavoritePlayerController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PeopleWords $words,
        readonly private PeopleWhoComeBack $peopleWhoComeBack,
        readonly private CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pridat-hrace-k-oblibenym/{playerId}',
            'en' => '/en/add-player-to-favorites/{playerId}',
            'es' => '/es/anadir-jugador-a-favoritos/{playerId}',
            'ja' => '/ja/お気に入りに追加/{playerId}',
            'fr' => '/fr/ajouter-joueur-favoris/{playerId}',
            'de' => '/de/spieler-zu-favoriten-hinzufuegen/{playerId}',
        ],
        name: 'add_player_to_favorite',
    )]
    #[Route(
        path: [
            'cs' => '/odebrat-hrace-z-oblibenych/{playerId}',
            'en' => '/en/remove-player-from-favorites/{playerId}',
            'es' => '/es/eliminar-jugador-de-favoritos/{playerId}',
            'ja' => '/ja/お気に入りから削除/{playerId}',
            'fr' => '/fr/retirer-joueur-favoris/{playerId}',
            'de' => '/de/spieler-aus-favoriten-entfernen/{playerId}',
        ],
        name: 'remove_player_from_favorite',
    )]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user, string $playerId): Response
    {
        /** @var string $routeName */
        $routeName = $request->attributes->get('_route');
        // The player header offers the toggle on every page of the player - back to the page it was used on
        $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'));

        try {
            if ($routeName === 'add_player_to_favorite') {
                $this->messageBus->dispatch(
                    new AddPlayerToFavorites($user->getUserIdentifier(), $playerId),
                );

                $this->addFlash('success', $this->translator->trans('flashes.puzzler_added_to_favorites'));
            }

            if ($routeName === 'remove_player_from_favorite') {
                $this->messageBus->dispatch(
                    new RemovePlayerFromFavorites($user->getUserIdentifier(), $playerId),
                );

                $this->sayItIsGone($playerId, $returnUrl);
            }
        } catch (HandlerFailedException $exception) {
            $realException = $exception->getPrevious();

            if ($realException instanceof CanNotFavoriteYourself) {
                $this->addFlash('danger', $this->translator->trans('flashes.can_not_favorite_yourself'));
            }

            if ($realException instanceof PlayerIsAlreadyInFavorites) {
                $this->addFlash('warning', $this->translator->trans('flashes.player_already_in_favorites'));
            }

            if ($realException instanceof PlayerIsNotInFavorites) {
                $this->addFlash('warning', $this->translator->trans('flashes.player_not_in_favorites'));
            }

            if ($realException instanceof PlayerNotFound) {
                return $this->redirectToRoute('my_profile');
            }
        }

        if ($returnUrl !== null) {
            return $this->redirect($returnUrl->path);
        }

        return $this->redirectToRoute('player_profile', [
            'playerId' => $playerId,
        ]);
    }

    /**
     * At once, with Undo (docs/features/undo.md "People")
     */
    private function sayItIsGone(string $playerId, null|ReturnUrl $returnUrl): void
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $message = $this->words->leftFavorites($viewer === null ? null : $this->words->ofPlayer($playerId, $viewer->playerId));

        if ($viewer === null || $this->peopleWhoComeBack->toFavorites($viewer->playerId, $playerId) === false) {
            $this->addFlash('success', $message);

            return;
        }

        $undo = new UndoOffer(
            $this->generateUrl('remove_player_from_favorite_undo', ['playerId' => $playerId]),
            $viewer->playerId,
            [
                '_token' => $this->csrfTokenManager->getToken(UndoRemoveFavoritePlayerController::CSRF_TOKEN_ID)->getValue(),
                'return' => $returnUrl->path ?? '',
            ],
        );

        $this->addFlash(UndoOffer::FLASH, $undo->flash($message));
    }
}
