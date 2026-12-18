<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CollectionSharing;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ChangeCollectionViewerLevel;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionLevel;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a chosen person may do with one of the player's custom collections, on "Who can see <collection>"
 * (docs/features/collections/types-and-look.md "Adding together"). Letting somebody add is part of the membership, taking
 * it back never is.
 */
final class ChangeCollectionViewerLevelController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionRepository $collectionRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws PlayerNotFound
     */
    #[Route(
        path: '/{_locale}/who-can-see-collection/{collectionId}/{playerId}/level',
        name: 'collection_sharing_level',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId, string $playerId): Response
    {
        if ($this->isCsrfTokenValid(CollectionSharingController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $owner = $this->retrieveLoggedUserProfile->getProfile();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $level = CollectionLevel::tryFrom($request->request->getString('level')) ?? throw new BadRequestHttpException();
        // The main collection ("main") has no levels: not a uuid, so it is not found here
        $collection = $this->collectionRepository->get($collectionId);

        if ($collection->player->id->toString() !== $owner->playerId) {
            throw new CollectionNotFound();
        }

        if ($level->adds() && $owner->activeMembership === false) {
            $this->addFlash('warning', $this->translator->trans('collection_sharing.level.members_only'));
        } else {
            $this->messageBus->dispatch(new ChangeCollectionViewerLevel($owner->playerId, $collection->id->toString(), $playerId, $level));
            $this->addFlash('success', $this->translator->trans('collection_sharing.level.changed'));
        }

        return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
    }
}
