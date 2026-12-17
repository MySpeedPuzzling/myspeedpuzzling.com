<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\FormData\CollectionFormData;
use SpeedPuzzling\Web\FormType\CollectionFormType;
use SpeedPuzzling\Web\Message\ChangeDefaultCollection;
use SpeedPuzzling\Web\Message\EditCollection;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionPreselection;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EditCollectionController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionRepository $collectionRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetCollectionViewers $getCollectionViewers,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws CollectionNotFound
     */
    #[Route(
        path: [
            'cs' => '/upravit-kolekci/{collectionId}',
            'en' => '/en/edit-collection/{collectionId}',
            'es' => '/es/editar-coleccion/{collectionId}',
            'ja' => '/ja/コレクションを編集/{collectionId}',
            'fr' => '/fr/modifier-collection/{collectionId}',
            'de' => '/de/sammlung-bearbeiten/{collectionId}',
        ],
        name: 'edit_collection',
    )]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $returnTo = $request->query->getString('returnTo', 'library');

        $collection = $this->collectionRepository->get($collectionId);

        if ($collection->player->id->toString() !== $player->playerId) {
            throw new CollectionNotFound();
        }

        $collectionOverview = new CollectionOverview(
            playerId: $collection->player->id->toString(),
            collectionId: $collection->id->toString(),
            name: $collection->name,
            description: $collection->description,
            visibility: $collection->visibility,
            type: $collection->type,
        );

        $formData = CollectionFormData::fromCollectionOverview($collectionOverview);

        $wasDefault = CollectionPreselection::defaultOf($player) === $collectionId;
        $formData->isDefault = $wasDefault;

        $form = $this->createForm(CollectionFormType::class, $formData, ['with_default' => $player->activeMembership]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->messageBus->dispatch(
                new EditCollection(
                    collectionId: $collectionId,
                    playerId: $player->playerId,
                    name: $formData->name ?? '',
                    description: $formData->description,
                    visibility: $formData->visibility,
                ),
            );

            // Ticked = this one, unticked while it was the default = back to the system collection
            if ($player->activeMembership && $formData->isDefault !== $wasDefault) {
                $this->messageBus->dispatch(new ChangeDefaultCollection(
                    playerId: $player->playerId,
                    collectionId: $formData->isDefault ? $collectionId : null,
                ));
            }

            // "Only people I choose" with nobody chosen yet (or asked from the sharing page): go and choose them
            if ($formData->visibility === CollectionVisibility::Shared) {
                $nobodyYet = $this->getCollectionViewers->countOf($player->playerId, $collectionId) === 0;

                if ($nobodyYet || $returnTo === 'sharing') {
                    $this->addFlash('success', $this->translator->trans($nobodyYet ? 'collection_sharing.now_choose' : 'collections.flash.updated'));

                    return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
                }
            }

            $this->addFlash('success', $this->translator->trans('collections.flash.updated'));

            if ($returnTo === 'detail') {
                return $this->redirectToRoute('collection_detail', ['collectionId' => $collectionId]);
            }

            return $this->redirectToRoute('puzzle_library', ['playerId' => $player->playerId]);
        }

        $cancelUrl = $returnTo === 'detail'
            ? $this->generateUrl('collection_detail', ['collectionId' => $collectionId])
            : $this->generateUrl('puzzle_library', ['playerId' => $player->playerId]);

        $template = $request->headers->get('Turbo-Frame') === 'modal-frame'
            ? 'collections/_edit_modal.html.twig'
            : 'collections/edit.html.twig';

        return $this->render($template, [
            'form' => $form,
            'collection' => $collectionOverview,
            'sharing_url' => $this->generateUrl('collection_sharing', ['collectionId' => $collectionId]),
            'player' => $player,
            'cancelUrl' => $cancelUrl,
        ]);
    }
}
