<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventCollection;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\EventCollectionEntry;
use SpeedPuzzling\Web\Exceptions\EventCollectionEntriesLimitReached;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotOpen;
use SpeedPuzzling\Web\Message\AddPuzzlesToEventCollection;
use SpeedPuzzling\Web\Query\FindPuzzlesByScannedEan;
use SpeedPuzzling\Web\Query\GetEventCollectionPuzzles;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionView;
use SpeedPuzzling\Web\Results\EventCollection\OwnEventPuzzle;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Add puzzles" to an event's collection (docs/features/collections/event-collections.md "Adding"): search by name, brand
 * code or barcode, or scan; below an empty field the player's own puzzles there. One tap adds - the answer is a stream of
 * the one row, so the search stays as it is. Somebody who has to say "I'm going" first is told so here.
 */
final class AddToEventCollectionController extends AbstractController
{
    private const int RESULTS = 20;
    private const int MAX_QUERY_LENGTH = 200;

    public function __construct(
        private readonly EventCollectionAccess $eventCollectionAccess,
        private readonly GetEventCollectionPuzzles $getEventCollectionPuzzles,
        private readonly SearchPuzzle $searchPuzzle,
        private readonly FindPuzzlesByScannedEan $findPuzzlesByScannedEan,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle-na-akci/{collectionId}/pridat',
            'en' => '/en/event-puzzles/{collectionId}/add',
            'es' => '/es/puzzles-del-evento/{collectionId}/anadir',
            'ja' => '/ja/event-puzzles/{collectionId}/add',
            'fr' => '/fr/puzzles-evenement/{collectionId}/ajouter',
            'de' => '/de/event-puzzles/{collectionId}/hinzufuegen',
        ],
        name: 'event_collection_add',
        requirements: ['collectionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $collection = $this->eventCollectionAccess->get($collectionId, $player->playerId);
        $search = mb_substr(trim($request->query->getString('q')), 0, self::MAX_QUERY_LENGTH);

        if ($request->isMethod('POST')) {
            return $this->add($request, $collection, $player->playerId, $search);
        }

        if ($collection->canAdd() === false && $collection->canAddOnceGoing() === false) {
            return $this->redirectToRoute('event_collection', ['collectionId' => $collection->collectionId]);
        }

        $own = $this->getEventCollectionPuzzles->ownPuzzles($collection);

        return $this->render('event_collection/add.html.twig', [
            'collection' => $collection,
            'search' => $search,
            'results' => $search !== '' && $collection->canAdd() ? $this->find($search) : [],
            'own' => $own,
            'own_entries' => self::entriesByPuzzle($own),
            'limit' => EventCollectionEntry::MAX_PER_PERSON,
            'is_private' => $player->isPrivateProfile,
        ]);
    }

    private function add(Request $request, EventCollectionView $collection, string $playerId, string $search): Response
    {
        if ($this->isCsrfTokenValid(EventCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $puzzleId = $request->request->getString('puzzleId');
        $refusal = null;

        try {
            $outcome = $this->messageBus
                ->dispatch(new AddPuzzlesToEventCollection($playerId, $collection->collectionId, [$puzzleId]))
                ->last(HandledStamp::class)
                ?->getResult();

            // Secret, deleted or never there: one answer for all
            if ($outcome instanceof SelectedPuzzlesOutcome && $outcome->skipped > 0) {
                $refusal = $this->translator->trans('event_collection.add.not_possible');
            }
        } catch (HandlerFailedException $exception) {
            $refusal = match (true) {
                $exception->getPrevious() instanceof EventCollectionEntriesLimitReached => $this->translator->trans('event_collection.add.limit', ['%count%' => EventCollectionEntry::MAX_PER_PERSON]),
                $exception->getPrevious() instanceof EventCollectionNotOpen => $this->translator->trans('event_collection.add.closed'),
                default => throw $exception,
            };
        }

        if ($request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
            $own = $this->getEventCollectionPuzzles->ownPuzzles($collection);
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('event_collection/_row_stream.html.twig', [
                'collection' => $collection,
                'puzzle_id' => strtolower($puzzleId),
                'entry_id' => self::entriesByPuzzle($own)[strtolower($puzzleId)] ?? null,
                'own_count' => count($own),
                'refusal' => $refusal,
                'search' => $search,
            ], new Response(status: $refusal !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        }

        $this->addFlash($refusal !== null ? 'warning' : 'success', $refusal ?? $this->translator->trans('event_collection.add.added'));

        return $this->redirectToRoute('event_collection_add', [
            'collectionId' => $collection->collectionId,
            ...($search !== '' ? ['q' => $search] : []),
        ], Response::HTTP_SEE_OTHER);
    }

    /**
     * A whole barcode goes through the scanner's lookup, which also finds a misread one; everything else is the search of
     * the puzzle database. Neither ever finds a secret puzzle.
     *
     * @return list<PuzzleOverview>
     */
    private function find(string $search): array
    {
        if (preg_match('/^\d{8,14}$/', $search) === 1) {
            $scanned = $this->findPuzzlesByScannedEan->byEan($search)->puzzles;

            if ($scanned !== []) {
                return $scanned;
            }
        }

        return $this->searchPuzzle->byUserInput(
            brandId: null,
            search: $search,
            pieces: PiecesRange::any(),
            tag: null,
            sortBy: 'best-match',
            limit: self::RESULTS,
        );
    }

    /**
     * @param list<OwnEventPuzzle> $own
     *
     * @return array<string, string> puzzle id => the player's entry
     */
    private static function entriesByPuzzle(array $own): array
    {
        $entries = [];

        foreach ($own as $puzzle) {
            $entries[strtolower($puzzle->puzzleId)] = $puzzle->entryId;
        }

        return $entries;
    }
}
