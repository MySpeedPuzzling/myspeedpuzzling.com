<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Component\Security\Core\User\UserInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\FormData\CollectionFormData;
use SpeedPuzzling\Web\FormType\CollectionFormType;
use SpeedPuzzling\Web\Message\ChangeDefaultCollection;
use SpeedPuzzling\Web\Message\CreateCollection;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Services\CollectionPeople;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CreateCollectionController extends AbstractController
{
    public function __construct(
        readonly private PlayerRepository $playerRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionPeople $collectionPeople,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/vytvorit-kolekci',
            'en' => '/en/create-collection',
            'es' => '/es/crear-coleccion',
            'ja' => '/ja/コレクションを作成',
            'fr' => '/fr/creer-collection',
            'de' => '/de/sammlung-erstellen',
        ],
        name: 'create_collection',
    )]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        // Check if user has active membership to create collections
        if ($player->activeMembership === false) {
            $this->addFlash('info', $this->translator->trans('collections.flash.membership_required'));

            return $this->redirectToRoute('puzzle_library', ['playerId' => $player->playerId]);
        }

        // Get Player entity for Message
        $playerEntity = $this->playerRepository->getByUserIdCreateIfNotExists($user->getUserIdentifier());
        $formData = new CollectionFormData();

        $form = $this->createForm(CollectionFormType::class, $formData, [
            'with_default' => true,
            'with_look' => true,
            'with_people' => true,
            'people_placeholder' => $this->translator->trans('collections.form.people_placeholder'),
            'action' => $this->generateUrl('create_collection'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $collectionId = Uuid::uuid7()->toString();

            $this->messageBus->dispatch(
                new CreateCollection(
                    collectionId: $collectionId,
                    playerId: $playerEntity->id->toString(),
                    name: $formData->name ?? '',
                    description: $formData->description,
                    visibility: $formData->visibility,
                    type: $formData->type ?? CollectionType::Owned,
                    icon: $formData->icon,
                    color: $formData->color,
                ),
            );

            // Only a collection of own puzzles can be the default (docs/features/collections/default-collection.md)
            if ($formData->isDefault && ($formData->type ?? CollectionType::Owned)->countsAsOwned()) {
                $this->messageBus->dispatch(new ChangeDefaultCollection(playerId: $playerEntity->id->toString(), collectionId: $collectionId));
            }

            // "Only people I choose": the people picked in the same form
            if ($formData->visibility === CollectionVisibility::Shared && self::peopleSent($request, $form->getName()) && $this->collectionPeople->save($playerEntity->id->toString(), $collectionId, $formData->players) === false) {
                $this->addFlash('warning', $this->translator->trans('collection_sharing.limit_reached', ['%limit%' => CollectionViewer::MAX_PER_COLLECTION]));
            }

            $this->addFlash('success', $this->translator->trans('collections.flash.created'));

            return $this->redirectToRoute('puzzle_library', ['playerId' => $player->playerId]);
        }

        $template = $request->headers->get('Turbo-Frame') === 'modal-frame'
            ? 'collections/_create_modal.html.twig'
            : 'collections/create.html.twig';

        return $this->render($template, [
            'form' => $form,
            'player' => $player,
            'cancelUrl' => $this->generateUrl('puzzle_library', ['playerId' => $player->playerId]),
        ]);
    }

    /**
     * The people field is drawn only once "Only people I choose" is picked - absent = leave the people as they are
     */
    public static function peopleSent(Request $request, string $formName): bool
    {
        return array_key_exists('players', $request->request->all($formName));
    }
}
