<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SharedCollection;

use SpeedPuzzling\Web\Exceptions\CollectionChangeNotAllowed;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\AddPuzzleToSharedCollection;
use SpeedPuzzling\Web\Query\FindPuzzlesByScannedEan;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPuzzlesOnSharedCollection;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PiecesRange;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Add puzzles" to a collection somebody else shared with the player (docs/features/collections/types-and-look.md "Adding
 * together"): search by name, brand code or barcode, or scan; below an empty field what they added already. One tap adds -
 * also from the puzzle's own "Add to collection" window - and the answer is a stream of that one button.
 */
final class AddToSharedCollectionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'shared_collection';

    private const int RESULTS = 20;
    private const int MAX_QUERY_LENGTH = 200;

    public function __construct(
        private readonly CollectionRepository $collectionRepository,
        private readonly CollectionAccess $collectionAccess,
        private readonly GetPlayerProfile $getPlayerProfile,
        private readonly GetPuzzlesOnSharedCollection $getPuzzlesOnSharedCollection,
        private readonly SearchPuzzle $searchPuzzle,
        private readonly FindPuzzlesByScannedEan $findPuzzlesByScannedEan,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}/pridat-puzzle',
            'en' => '/en/collection/{collectionId}/add-puzzles',
            'es' => '/es/coleccion/{collectionId}/anadir-puzzles',
            'ja' => '/ja/collection/{collectionId}/add-puzzles',
            'fr' => '/fr/collection/{collectionId}/ajouter-puzzles',
            'de' => '/de/sammlung/{collectionId}/puzzles-hinzufuegen',
        ],
        name: 'shared_collection_add',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $search = mb_substr(trim($request->query->getString('q')), 0, self::MAX_QUERY_LENGTH);

        if ($request->isMethod('POST')) {
            return $this->add($request, $collectionId, $player->playerId, $search);
        }

        $collection = $this->collectionRepository->get($collectionId);
        $collectionId = $collection->id->toString();
        $ownerId = $collection->player->id->toString();

        // Their own has the add form - an organization's collection is added to here by its whole team, holder included
        if ($ownerId === $player->playerId && $collection->organization === null) {
            return $this->redirectToRoute('puzzle_add', ['mode' => 'collection', 'collection' => $collectionId]);
        }

        if ($this->collectionAccess->canAdd($ownerId, $collectionId, $collection->visibility, $collection->organization?->id->toString()) === false) {
            return $this->redirectToRoute('collection_detail', ['collectionId' => $collectionId]);
        }

        // What this page names is the chosen people's only
        $this->collectionAccess->noteSharedCollectionShown();

        $results = $search !== '' ? $this->find($search) : [];

        return $this->render('shared_collection/add.html.twig', [
            'collection_id' => $collectionId,
            'collection_name' => $collection->name,
            'owner' => $this->getPlayerProfile->byId($ownerId),
            // An organization's collection names the organization (organization-collections.md O13)
            'organization_name' => $collection->organization?->name,
            'search' => $search,
            'results' => $results,
            'on_list' => $this->getPuzzlesOnSharedCollection->among(array_column($results, 'puzzleId'), $player->playerId, $collectionId),
            'added' => $search === '' ? $this->getPuzzlesOnSharedCollection->addedBy($player->playerId, $collectionId) : [],
            'added_count' => $this->getPuzzlesOnSharedCollection->countAddedBy($player->playerId, $collectionId),
        ]);
    }

    private function add(Request $request, string $collectionId, string $playerId, string $search): Response
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $puzzleId = strtolower($request->request->getString('puzzleId'));
        $refusal = null;

        try {
            $this->messageBus->dispatch(new AddPuzzleToSharedCollection($playerId, $collectionId, $puzzleId));
        } catch (CollectionNotFound | CollectionChangeNotAllowed) {
            $refusal = $this->translator->trans('shared_collection.not_allowed');
        } catch (PuzzleNotFound | PuzzleNotRevealedYet) {
            // Secret, deleted or never there: one answer for all
            $refusal = $this->translator->trans('event_collection.add.not_possible');
        }

        if ($request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('shared_collection/_row_stream.html.twig', [
                'collection_id' => $collectionId,
                'puzzle_id' => $puzzleId,
                'on_list' => $refusal === null ? $this->getPuzzlesOnSharedCollection->among([$puzzleId], $playerId, $collectionId)[$puzzleId] ?? null : null,
                'added_count' => $refusal === null ? $this->getPuzzlesOnSharedCollection->countAddedBy($playerId, $collectionId) : null,
                'refusal' => $refusal,
                'search' => $search,
            ], new Response(status: $refusal !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        }

        $this->addFlash($refusal !== null ? 'warning' : 'success', $refusal ?? $this->translator->trans('event_collection.add.added'));

        return $this->redirectToRoute('shared_collection_add', [
            'collectionId' => $collectionId,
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
}
