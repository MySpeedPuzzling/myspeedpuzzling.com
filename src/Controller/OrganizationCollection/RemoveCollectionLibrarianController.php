<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\RemoveCollectionLibrarian;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Security\CollectionVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The team takes a librarian off a collection (organization-collections.md O23). The address names the entry on the list,
 * not the player: a librarian private to the team member is only a #code to them.
 */
final class RemoveCollectionLibrarianController extends AbstractController
{
    public function __construct(
        readonly private CollectionRepository $collectionRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: '/{_locale}/collection/{collectionId}/librarians/{collectionLibrarianId}/remove',
        name: 'collection_librarian_remove',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId, string $collectionLibrarianId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $collection = $this->collectionRepository->get($collectionId);

        if ($player === null || $this->isGranted(CollectionVoter::GOVERN, $collection) === false) {
            throw new CollectionNotFound();
        }

        if ($this->isCsrfTokenValid(OrganizationCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        // The handler asks the team afresh
        $this->messageBus->dispatch(new RemoveCollectionLibrarian($player->playerId, $collection->id->toString(), $collectionLibrarianId));

        $this->addFlash('success', $this->translator->trans('organization_collection.librarians.removed'));

        return $this->redirectToRoute('organization_collection', ['collectionId' => $collection->id->toString()]);
    }
}
