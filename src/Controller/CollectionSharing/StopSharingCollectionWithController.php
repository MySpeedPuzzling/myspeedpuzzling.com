<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CollectionSharing;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\StopSharingCollectionWith;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Remove on "Who can see <collection>". Works without a membership too - taking visibility away must never be locked.
 */
final class StopSharingCollectionWithController extends AbstractController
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
        path: '/{_locale}/who-can-see-collection/{collectionId}/{playerId}/remove',
        name: 'collection_sharing_remove',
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

        $sharedCollectionId = null;

        if ($collectionId !== CollectionSharingController::MAIN) {
            $collection = $this->collectionRepository->get($collectionId);

            if ($collection->player->id->toString() !== $owner->playerId) {
                throw new CollectionNotFound();
            }

            $sharedCollectionId = $collection->id->toString();
        }

        $this->messageBus->dispatch(new StopSharingCollectionWith($owner->playerId, $sharedCollectionId, $playerId));

        $this->addFlash('success', $this->translator->trans('collection_sharing.removed'));

        return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
    }
}
