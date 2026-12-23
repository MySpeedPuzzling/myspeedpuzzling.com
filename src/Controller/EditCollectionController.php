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
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Services\CollectionPeople;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionPreselection;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Security\CollectionVoter;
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
        readonly private CollectionPeople $collectionPeople,
        readonly private GetCompetitionPermissions $getCompetitionPermissions,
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

        // An organization's collection: its team edits it, free, its type fixed (organization-collections.md O1, O5, O11)
        $attached = $collection->organization !== null;
        $holderId = $collection->player->id->toString();

        if ($holderId !== $player->playerId && $this->isGranted(CollectionVoter::LOOK_AFTER, $collection) === false) {
            throw new CollectionNotFound();
        }

        // A librarian edits the name, the description and the look - who can see it stays the team's (O23)
        $isLibrarian = $holderId !== $player->playerId && $this->isGranted(CollectionVoter::GOVERN, $collection) === false;

        $collectionOverview = new CollectionOverview(
            playerId: $collection->player->id->toString(),
            collectionId: $collection->id->toString(),
            name: $collection->name,
            description: $collection->description,
            visibility: $collection->visibility,
            type: $collection->type,
            icon: $collection->icon,
            color: $collection->color,
        );

        $formData = CollectionFormData::fromCollectionOverview($collectionOverview);

        $wasDefault = $attached === false && CollectionPreselection::defaultOf($player) === $collectionId;
        $formData->isDefault = $wasDefault;

        // The type, the look and adding people need a membership, like the collection itself; a lapsed member keeps them
        $member = $player->activeMembership || $attached;
        // The people are chosen on the holder's behalf - collection_viewer is the holder's
        $chosen = $member && $isLibrarian === false ? $this->collectionPeople->chosen($holderId, $collectionId) : [];
        $formData->players = array_map(static fn (array $option): string => $option['value'], $chosen);
        $types = $attached ? [$collection->type] : CollectionType::offered();

        if (in_array($collection->type, $types, true) === false) {
            $types[] = $collection->type;
        }

        $form = $this->createForm(CollectionFormType::class, $formData, [
            'with_default' => $member && $attached === false,
            'with_look' => $member,
            'with_people' => $member && $isLibrarian === false,
            'with_visibility' => $isLibrarian === false,
            'types' => $types,
            'chosen_people' => $chosen,
            'people_placeholder' => $this->translator->trans('collections.form.people_placeholder'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->messageBus->dispatch(
                new EditCollection(
                    collectionId: $collectionId,
                    playerId: $player->playerId,
                    name: $formData->name ?? '',
                    description: $formData->description,
                    visibility: $formData->visibility,
                    type: $member && $attached === false ? ($formData->type ?? $collection->type) : $collection->type,
                    icon: $member ? $formData->icon : $collection->icon,
                    color: $member ? $formData->color : $collection->color,
                ),
            );

            // Ticked = this one, unticked while it was the default = back to the system collection
            // (a list that is not of own puzzles can not be it - changing the type forgot it already)
            $isDefault = $formData->isDefault && ($formData->type ?? $collection->type)->countsAsOwned();

            if ($player->activeMembership && $attached === false && $isDefault !== $wasDefault) {
                $this->messageBus->dispatch(new ChangeDefaultCollection(
                    playerId: $player->playerId,
                    collectionId: $isDefault ? $collectionId : null,
                ));
            }

            // "Only people I choose": members pick the people right in the form; asked from the sharing page = back there
            if ($isLibrarian === false && $formData->visibility === CollectionVisibility::Shared) {
                if ($member && CreateCollectionController::peopleSent($request, $form->getName()) && $this->collectionPeople->save($holderId, $collectionId, $formData->players) === false) {
                    $this->addFlash('warning', $this->translator->trans('collection_sharing.limit_reached', ['%limit%' => CollectionViewer::MAX_PER_COLLECTION]));
                }

                if ($returnTo === 'sharing') {
                    $this->addFlash('success', $this->translator->trans('collections.flash.updated'));

                    return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
                }
            }

            $this->addFlash('success', $this->translator->trans('collections.flash.updated'));

            if ($returnTo === 'detail' || $attached) {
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
            'organization_name' => $collection->organization?->name,
            'sharing_url' => $this->generateUrl('collection_sharing', ['collectionId' => $collectionId]),
            'player' => $player,
            'cancelUrl' => $cancelUrl,
            // "Belongs to an organization": the holder of a collection of their own puzzles, on an organization's team
            'organization_link' => ($attached && $isLibrarian === false) || ($attached === false && $collection->type === CollectionType::Owned && $this->getCompetitionPermissions->forPlayer($player->playerId)->organizationIds() !== [])
                ? $this->generateUrl('organization_collection', ['collectionId' => $collectionId])
                : null,
        ]);
    }
}
