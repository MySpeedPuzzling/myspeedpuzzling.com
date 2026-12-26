<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Message\RemovePuzzleFromCollection;
use SpeedPuzzling\Web\Query\GetPuzzleCollections;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\CollectionRemovalResponder;
use SpeedPuzzling\Web\Services\DoneItemResponder;
use SpeedPuzzling\Web\Services\RemovalWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Turbo\TurboBundle;

final class RemovePuzzleFromCollectionController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private GetPuzzleCollections $getPuzzleCollections,
        readonly private CollectionRemovalResponder $responder,
        readonly private RemovalWords $words,
        readonly private CollectionRepository $collectionRepository,
        readonly private DoneItemResponder $doneItemResponder,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{puzzleId}/odebrat',
            'en' => '/en/collections/{puzzleId}/remove',
            'es' => '/es/colecciones/{puzzleId}/eliminar',
            'ja' => '/ja/collections/{puzzleId}/remove',
            'fr' => '/fr/collections/{puzzleId}/supprimer',
            'de' => '/de/sammlungen/{puzzleId}/entfernen',
        ],
        name: 'collection_remove',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $puzzleId,
    ): Response {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $collectionId = $request->request->getString('collectionId');
        $collectionId = in_array($collectionId, ['', Collection::SYSTEM_ID], true) ? null : $collectionId;
        // Whoever sent an id that is on no list of theirs is told nothing about it
        $item = $this->getPuzzleCollections->onList($loggedPlayer->playerId, $puzzleId, $collectionId);

        $this->messageBus->dispatch(new RemovePuzzleFromCollection(
            playerId: $loggedPlayer->playerId,
            puzzleId: $puzzleId,
            collectionId: $collectionId,
        ));

        $message = $this->words->leftCollection($puzzleId, $item?->storedCollectionName(), wasThere: $item !== null);

        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            // A finished puzzle taken off a To do or Ordered list: only the Done section of the page changes
            if ($request->request->getString('context') === 'done-section' && $collectionId !== null) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                return $this->doneItemResponder->removedFromDone($this->collectionRepository->get($collectionId), $puzzleId, $message);
            }

            return $this->responder->answer($request, $loggedPlayer->playerId, $puzzleId, $collectionId, $message);
        }

        // Non-Turbo request: redirect with flash message
        $this->addFlash('success', $message);

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
    }
}
