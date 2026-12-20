<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CollectionSharing;

use SpeedPuzzling\Web\Entity\CollectionViewer;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\CollectionViewersLimitReached;
use SpeedPuzzling\Web\Message\ShareCollectionWith;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One tap on a suggested person (somebody the owner follows) on "Who can see <collection>".
 */
final class ShareCollectionWithController extends AbstractController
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
        path: '/{_locale}/who-can-see-collection/{collectionId}/{playerId}/add',
        name: 'collection_sharing_add',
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

            // Custom collections are members-only, and so is choosing who sees one
            if ($owner->activeMembership === false) {
                $this->addFlash('warning', $this->translator->trans('collection_sharing.members_only'));

                return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
            }

            $sharedCollectionId = $collection->id->toString();
        }

        try {
            $this->messageBus->dispatch(new ShareCollectionWith($owner->playerId, $sharedCollectionId, $playerId));
            $this->addFlash('success', $this->translator->trans('collection_sharing.added'));
        } catch (HandlerFailedException $exception) {
            if (!$exception->getPrevious() instanceof CollectionViewersLimitReached) {
                throw $exception;
            }

            $this->addFlash('warning', $this->translator->trans('collection_sharing.limit_reached', [
                '%limit%' => CollectionViewer::MAX_PER_COLLECTION,
            ]));
        }

        return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
    }
}
