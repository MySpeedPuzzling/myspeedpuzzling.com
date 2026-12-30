<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Message\ReturnLentPuzzle;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Query\GetOrganizationLoanHistory;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\ClubLoan;
use SpeedPuzzling\Web\Security\CollectionVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\WhoAddedPuzzles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * A team member records that a club loan came back (organization-collections.md O7) - the same message as a player's own
 * return; ReturnLentPuzzleHandler lets the organization's team and the collection's librarians record it.
 */
final class OrganizationCollectionReturnController extends AbstractController
{
    public function __construct(
        readonly private CollectionRepository $collectionRepository,
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private GetOrganizationLoanHistory $getOrganizationLoanHistory,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private WhoAddedPuzzles $whoAddedPuzzles,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}/vraceno/{lentPuzzleId}',
            'en' => '/en/collection/{collectionId}/returned/{lentPuzzleId}',
            'es' => '/es/coleccion/{collectionId}/devuelto/{lentPuzzleId}',
            'ja' => '/ja/collection/{collectionId}/returned/{lentPuzzleId}',
            'fr' => '/fr/collection/{collectionId}/rendu/{lentPuzzleId}',
            'de' => '/de/sammlung/{collectionId}/zurueck/{lentPuzzleId}',
        ],
        name: 'organization_collection_return',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId, string $lentPuzzleId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $collection = $this->collectionRepository->get($collectionId);

        if ($player === null || $collection->organization === null) {
            throw new CollectionNotFound();
        }

        if ($this->isCsrfTokenValid(OrganizationCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $organizationId = $collection->organization->id->toString();

        // The answer draws who has what, so it is for whoever looks after the collection - the handler checks them afresh
        if ($this->isGranted(CollectionVoter::LOOK_AFTER, $collection) === false) {
            throw new CollectionNotFound();
        }

        // A librarian is told less of who had it than the team (O23)
        $librarianId = $this->isGranted(CollectionVoter::GOVERN, $collection) ? null : $player->playerId;

        // Read first: a return deletes the loan, and with it who had the puzzle
        $loan = $this->loanBy($lentPuzzleId, $organizationId, $librarianId);
        $type = 'success';

        try {
            $this->messageBus->dispatch(new ReturnLentPuzzle(lentPuzzleId: $lentPuzzleId, actingPlayerId: $player->playerId));
            $message = match (true) {
                // Kept secret by a competition since it was lent: it comes back unnamed
                $loan === null || $this->secretPuzzleAccess->isHiddenFromViewer($loan->puzzleId) => $this->translator->trans('organization_collection.lend.returned_plain'),
                $loan->borrowerName === null => $this->translator->trans('organization_collection.lend.returned_unnamed', ['%puzzle%' => $this->getPuzzleOverview->byId($loan->puzzleId)->puzzleName]),
                default => $this->translator->trans('organization_collection.lend.returned_flash', ['%puzzle%' => $this->getPuzzleOverview->byId($loan->puzzleId)->puzzleName, '%name%' => $loan->borrowerName]),
            };
        } catch (LentPuzzleNotFound) {
            $type = 'warning';
            $message = $this->translator->trans('lend_borrow.flash.no_longer_available');
        }

        // The form sits on a card: only its last row changes (organization-collections.md O24). The puzzle comes along, a
        // loan somebody else has just closed names it no more
        $puzzleId = strtolower($request->request->getString('puzzleId'));

        if (
            Uuid::isValid($puzzleId)
            && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT
            && $this->secretPuzzleAccess->isHiddenFromViewer($puzzleId) === false
        ) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            // Taken off the collection while it was out: it has no card, its row stands below the list
            if ($this->getOrganizationCollectionLoans->onShelf($organizationId, [$puzzleId], $collection->id->toString()) === []) {
                return $this->render('organization_collection/_off_the_list_changed_stream.html.twig', [
                    'loans' => $this->getOrganizationCollectionLoans->takenOffWhileOut($organizationId, $collection->id->toString(), $librarianId),
                    'collection_id' => $collection->id->toString(),
                    'message' => $message,
                    'type' => $type,
                ]);
            }

            return $this->render('organization_collection/_loan_changed_stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'puzzle_name' => $this->getPuzzleOverview->byId($puzzleId)->puzzleName,
                'collection_id' => $collection->id->toString(),
                'loan' => $this->getOrganizationCollectionLoans->open($organizationId, $librarianId)[$puzzleId] ?? null,
                'who_added' => $this->whoAddedPuzzles->ofPuzzle($collection, $puzzleId),
                'times' => $this->getOrganizationLoanHistory->times($organizationId, $librarianId)[$puzzleId] ?? 0,
                'slug' => $collection->organization->slug,
                'message' => $message,
                'type' => $type,
            ]);
        }

        $this->addFlash($type, $message);

        return $this->redirectToRoute('collection_detail', ['collectionId' => $collection->id->toString()]);
    }

    private function loanBy(string $loanId, string $organizationId, null|string $librarianId): null|ClubLoan
    {
        return array_find(
            $this->getOrganizationCollectionLoans->open($organizationId, $librarianId),
            static fn (ClubLoan $loan): bool => $loan->loanId === strtolower($loanId),
        );
    }
}
