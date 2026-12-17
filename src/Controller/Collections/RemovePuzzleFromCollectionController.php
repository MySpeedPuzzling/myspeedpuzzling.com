<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Message\RemovePuzzleFromCollection;
use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\DoneItemResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class RemovePuzzleFromCollectionController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        readonly private GetBorrowedPuzzles $getBorrowedPuzzles,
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

        // Get collectionId from request body
        $collectionId = $request->request->get('collectionId');

        // Handle special system collection marker
        if ($collectionId === '__system_collection__' || $collectionId === '') {
            $collectionId = null;
        }

        $this->messageBus->dispatch(new RemovePuzzleFromCollection(
            playerId: $loggedPlayer->playerId,
            puzzleId: $puzzleId,
            collectionId: is_string($collectionId) ? $collectionId : null,
        ));

        // Check if this is a Turbo request
        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            $context = $request->request->getString('context', 'detail');
            $currentCollectionId = $request->request->getString('currentCollectionId', '');
            if ($currentCollectionId === '__system_collection__' || $currentCollectionId === '') {
                $currentCollectionId = null;
            }

            // A finished puzzle taken off a To do or Ordered list: only the Done section of the page changes
            if ($context === 'done-section' && is_string($collectionId)) {
                return $this->doneItemResponder->removedFromDone(
                    $this->collectionRepository->get($collectionId),
                    $puzzleId,
                    $this->translator->trans('collections.flash.puzzle_removed'),
                );
            }

            // Different response based on context
            if ($context === 'list' || $context === 'collection-detail') {
                // Called from collection detail page - remove item, update count, possibly show empty state
                $remainingCount = $this->getCollectionItems->countByCollectionAndPlayer(
                    is_string($collectionId) ? $collectionId : null,
                    $loggedPlayer->playerId,
                );

                // Fetch puzzle statuses for dropdown update
                $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);

                $removedFromCollectionId = is_string($collectionId) ? $collectionId : '__system_collection__';
                $currentCollectionIdForTemplate = $currentCollectionId ?? '__system_collection__';

                $templateParams = [
                    'puzzle_id' => $puzzleId,
                    'removed_from_collection_id' => $removedFromCollectionId,
                    'current_collection_id' => $currentCollectionIdForTemplate,
                    'remaining_count' => $remainingCount,
                    'message' => $this->translator->trans('collections.flash.puzzle_removed'),
                    'puzzle_statuses' => $puzzleStatuses,
                    'context' => $context,
                    'source_collection_id' => $currentCollectionId,
                ];

                // If removing from a different collection, fetch the item for card replacement
                if ($context === 'collection-detail' && $removedFromCollectionId !== $currentCollectionIdForTemplate) {
                    $collectionItem = $this->getCollectionItems->getByPuzzleIdAndPlayerId(
                        $puzzleId,
                        $loggedPlayer->playerId,
                        $currentCollectionId,
                    );

                    $templateParams['item'] = $collectionItem;
                    $templateParams['collection_id'] = $currentCollectionIdForTemplate;
                }

                return $this->render('collections/_remove_from_list_stream.html.twig', $templateParams);
            }

            // Called from unsolved puzzles page
            if ($context === 'unsolved-detail') {
                $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);

                // Check if the puzzle is still unsolved (still in any collection)
                $unsolvedItem = $this->getUnsolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);

                // Get remaining count for unsolved puzzles (collection items + borrowed items)
                $remainingCount = $this->getUnsolvedPuzzles->countByPlayerId($loggedPlayer->playerId)
                    + $this->getBorrowedPuzzles->countUnsolvedByHolderId($loggedPlayer->playerId);

                $templateParams = [
                    'puzzle_id' => $puzzleId,
                    'puzzle_statuses' => $puzzleStatuses,
                    'message' => $this->translator->trans('collections.flash.puzzle_removed'),
                    'context' => $context,
                    'remaining_count' => $remainingCount,
                ];

                if ($unsolvedItem !== null) {
                    // Puzzle is still in some collection - replace card with updated dropdown
                    $templateParams['item'] = $unsolvedItem;
                }
                // If unsolvedItem is null, puzzle is no longer in any collection - card will be removed

                return $this->render('collections/_unsolved_stream.html.twig', $templateParams);
            }

            // Called from puzzle detail page - update badges and dropdown
            $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);

            return $this->render('collections/_stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'puzzle_statuses' => $puzzleStatuses,
                'message' => $this->translator->trans('collections.flash.puzzle_removed'),
            ]);
        }

        // Non-Turbo request: redirect with flash message
        $this->addFlash('success', $this->translator->trans('collections.flash.puzzle_removed'));

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
    }
}
