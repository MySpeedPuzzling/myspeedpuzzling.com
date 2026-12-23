<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\StopLookingAfterCollection;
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
 * A librarian stops looking after an organization's collection themselves (organization-collections.md O23).
 */
final class StopLookingAfterCollectionController extends AbstractController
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
        path: '/{_locale}/collection/{collectionId}/librarians/stop',
        name: 'collection_librarian_stop',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $collection = $this->collectionRepository->get($collectionId);

        // Only who looks after this very collection - the answer names it
        if ($player === null || $this->isGranted(CollectionVoter::LOOK_AFTER, $collection) === false) {
            throw new CollectionNotFound();
        }

        if ($this->isCsrfTokenValid(OrganizationCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        // The team looks after it without being its librarians: the handler answers 404
        $this->messageBus->dispatch(new StopLookingAfterCollection($player->playerId, $collection->id->toString()));

        // They may not be able to open the collection any more
        $this->addFlash('success', $this->translator->trans('organization_collection.librarians.stopped', ['%collection%' => $collection->name]));

        return $this->redirectToRoute('puzzle_library', ['playerId' => $player->playerId]);
    }
}
