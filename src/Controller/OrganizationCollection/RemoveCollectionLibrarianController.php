<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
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
 * The team takes a librarian off a collection, or a librarian stops looking after it themselves
 * (organization-collections.md O23).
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
     * @throws PlayerNotFound
     */
    #[Route(
        path: '/{_locale}/collection/{collectionId}/librarians/{playerId}/remove',
        name: 'collection_librarian_remove',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId, string $playerId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $collection = $this->collectionRepository->get($collectionId);
        $isTeam = $this->isGranted(CollectionVoter::GOVERN, $collection);

        // Outside the team only a librarian of this very collection, themselves - the answer names the collection
        $isLibrarianThemselves = $isTeam === false && $player !== null
            && strtolower($playerId) === $player->playerId
            && $this->isGranted(CollectionVoter::LOOK_AFTER, $collection);

        if ($player === null || ($isTeam === false && $isLibrarianThemselves === false)) {
            throw new CollectionNotFound();
        }

        if ($this->isCsrfTokenValid(OrganizationCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        // The handler asks the team afresh
        $this->messageBus->dispatch(new RemoveCollectionLibrarian($player->playerId, $collection->id->toString(), $playerId));

        if ($isTeam) {
            $this->addFlash('success', $this->translator->trans('organization_collection.librarians.removed'));

            return $this->redirectToRoute('organization_collection', ['collectionId' => $collection->id->toString()]);
        }

        // They may not be able to open the collection any more
        $this->addFlash('success', $this->translator->trans('organization_collection.librarians.stopped', ['%collection%' => $collection->name]));

        return $this->redirectToRoute('puzzle_library', ['playerId' => $player->playerId]);
    }
}
