<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\FormData\EditSystemCollectionFormData;
use SpeedPuzzling\Web\FormType\EditSystemCollectionFormType;
use SpeedPuzzling\Web\Controller\CollectionSharing\CollectionSharingController;
use SpeedPuzzling\Web\Message\EditSystemCollection;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EditSystemCollectionController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetCollectionViewers $getCollectionViewers,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/upravit-puzzle-kolekci/{playerId}',
            'en' => '/en/edit-puzzle-collection/{playerId}',
            'es' => '/es/editar-coleccion-puzzle/{playerId}',
            'ja' => '/ja/パズルコレクションを編集/{playerId}',
            'fr' => '/fr/modifier-collection-puzzle/{playerId}',
            'de' => '/de/puzzle-sammlung-bearbeiten/{playerId}',
        ],
        name: 'edit_system_collection',
    )]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user, string $playerId): Response
    {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();

        if ($loggedPlayer === null) {
            return $this->redirectToRoute('my_profile');
        }

        // Only allow editing own system collection
        if ($loggedPlayer->playerId !== $playerId) {
            throw new PlayerNotFound();
        }

        $player = $this->getPlayerProfile->byId($playerId);

        $formData = EditSystemCollectionFormData::fromVisibility($player->puzzleCollectionVisibility, $player->collectionIcon, $player->collectionColor);

        // Restyling needs a membership; a lapsed one keeps the look (docs/features/collections/types-and-look.md "Look")
        $form = $this->createForm(EditSystemCollectionFormType::class, $formData, ['with_look' => $loggedPlayer->activeMembership]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->messageBus->dispatch(
                new EditSystemCollection(
                    playerId: $playerId,
                    visibility: $formData->visibility ?? CollectionVisibility::Private,
                    icon: $formData->icon,
                    color: $formData->color,
                ),
            );

            // "Only people I choose" with nobody chosen yet (or asked from the sharing page): go and choose them
            if ($formData->visibility === CollectionVisibility::Shared) {
                $nobodyYet = $this->getCollectionViewers->countOf($playerId, null) === 0;

                if ($nobodyYet || $request->query->getString('returnTo') === 'sharing') {
                    $this->addFlash('success', $this->translator->trans($nobodyYet ? 'collection_sharing.now_choose' : 'collections.flash.system_updated'));

                    return $this->redirectToRoute('collection_sharing', ['collectionId' => CollectionSharingController::MAIN]);
                }
            }

            $this->addFlash('success', $this->translator->trans('collections.flash.system_updated'));

            return $this->redirectToRoute('puzzle_library', ['playerId' => $playerId]);
        }

        $template = $request->headers->get('Turbo-Frame') === 'modal-frame'
            ? 'collections/_edit_system_modal.html.twig'
            : 'collections/edit_system.html.twig';

        return $this->render($template, [
            'form' => $form,
            'player' => $player,
            'cancelUrl' => $this->generateUrl('puzzle_library', ['playerId' => $playerId]),
            'sharing_url' => $this->generateUrl('collection_sharing', ['collectionId' => CollectionSharingController::MAIN]),
        ]);
    }
}
