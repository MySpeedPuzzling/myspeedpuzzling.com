<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\FormData\LendPuzzleFormData;
use SpeedPuzzling\Web\FormType\LendPuzzleFormType;
use SpeedPuzzling\Web\Message\LendOrganizationPuzzles;
use SpeedPuzzling\Web\Query\GetBorrowRequests;
use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Query\GetOrganizationBorrowers;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Query\GetOrganizationLoanHistory;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\BorrowRequestItemOverview;
use SpeedPuzzling\Web\Results\BorrowRequestOverview;
use SpeedPuzzling\Web\Security\CollectionVoter;
use SpeedPuzzling\Web\Services\LendBorrowParticipantParser;
use SpeedPuzzling\Web\Services\OrganizationCollections\LentOutAnswer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\WhoAddedPuzzles;
use SpeedPuzzling\Web\Value\ClubLoanSeen;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * A team member or a librarian of the collection (O23) lends a puzzle of an organization's collection - a club loan (organization-collections.md O7). Free,
 * the same form as a player's own lend; the club's loan is listed on the collection page for the team. The lender is the
 * club, so the team member may borrow it themselves ("Borrow it myself", O20).
 */
final class OrganizationCollectionLendController extends AbstractController
{
    public const string MYSELF = 'borrow_myself';
    public const string DRAWN_WITH = 'drawn_with';

    public function __construct(
        readonly private CollectionRepository $collectionRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private GetOrganizationLoanHistory $getOrganizationLoanHistory,
        readonly private GetOrganizationBorrowers $getOrganizationBorrowers,
        readonly private GetBorrowRequests $getBorrowRequests,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private LendBorrowParticipantParser $participantParser,
        readonly private GetFavoritePlayers $getFavoritePlayers,
        readonly private LentOutAnswer $lentOutAnswer,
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
            'cs' => '/kolekce/{collectionId}/pujcit/{puzzleId}',
            'en' => '/en/collection/{collectionId}/lend/{puzzleId}',
            'es' => '/es/coleccion/{collectionId}/prestar/{puzzleId}',
            'ja' => '/ja/collection/{collectionId}/lend/{puzzleId}',
            'fr' => '/fr/collection/{collectionId}/preter/{puzzleId}',
            'de' => '/de/sammlung/{collectionId}/verleihen/{puzzleId}',
        ],
        name: 'organization_collection_lend',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId, string $puzzleId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $collection = $this->collectionRepository->get($collectionId);
        $organization = $collection->organization;

        if ($player === null || $organization === null || $this->isGranted(CollectionVoter::LOOK_AFTER, $collection) === false) {
            throw new CollectionNotFound();
        }

        $organizationId = $organization->id->toString();
        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        // Opened from a row of the tab "Lent out": that row is drawn again
        $lentOutRow = Uuid::isValid($request->query->getString('lent_out_row')) ? $request->query->getString('lent_out_row') : null;
        $listUrl = $lentOutRow !== null
            ? $this->generateUrl('organization_lent_out', ['slug' => $organization->slug])
            : $this->generateUrl('collection_detail', ['collectionId' => $collection->id->toString()]);

        // A librarian is told less of who has it than the team (O23)
        $librarianId = $this->isGranted(CollectionVoter::GOVERN, $collection) ? null : $player->playerId;

        // Opened from the request the club said yes to: whoever asked is filled in, and the page under the window is the request
        $ask = $this->askFor($request->query->getString('request'), $player->playerId, $organizationId, $puzzle->puzzleId);

        $form = $this->createForm(LendPuzzleFormType::class, new LendPuzzleFormData());

        // "Borrow it myself": the team member stands in for whatever the picker holds
        if ($request->request->has(self::MYSELF)) {
            $request->request->set($form->getName(), [
                ...$request->request->all($form->getName()),
                'borrowerCode' => '#' . $player->code,
            ]);
        }

        $form->handleRequest($request);

        // Inside the window the answer stays there; anything else (no JavaScript) is answered by the page
        $inWindow = $request->headers->get('Turbo-Frame') === 'modal-frame';
        $refusal = 'danger';
        // Somebody may lend it, take it back or pass it on while the window is open (none = drawn with the puzzle at home)
        $drawnWith = $request->request->getString(self::DRAWN_WITH) ?: null;

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var LendPuzzleFormData $data */
            $data = $form->getData();
            assert($data->borrowerCode !== null);

            try {
                $borrower = $this->participantParser->parseAnybody($data->borrowerCode);

                $this->messageBus->dispatch(new LendOrganizationPuzzles(
                    actingPlayerId: $player->playerId,
                    organizationId: $organizationId,
                    puzzleIds: [$puzzle->puzzleId],
                    borrowerPlayerId: $borrower->playerId,
                    borrowerName: $borrower->playerName,
                    notes: $data->notes,
                    collectionId: $collection->id->toString(),
                    seen: [new ClubLoanSeen($puzzle->puzzleId, $drawnWith)],
                ));

                // Read again: the card is drawn from it, and it names the borrower as the card does - somebody private to a
                // librarian stays the #code they typed
                $loan = $this->getOrganizationCollectionLoans->open($organizationId, $librarianId)[$puzzle->puzzleId] ?? null;
                $message = $borrower->playerId === $player->playerId
                    ? $this->translator->trans('organization_collection.lend.borrowed_flash', ['%puzzle%' => $puzzle->puzzleName, '%organization%' => $organization->name])
                    : $this->translator->trans('organization_collection.lend.lent_flash', ['%puzzle%' => $puzzle->puzzleName, '%name%' => $loan->borrowerName ?? $data->borrowerCode]);

                if ($inWindow && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
                    $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                    if ($lentOutRow !== null) {
                        return $this->lentOutAnswer->passedOn($request, $organization->slug, $lentOutRow, $message);
                    }

                    if ($ask !== null) {
                        $this->addFlash('success', $message);

                        return $this->render('_refresh_in_place_stream.html.twig');
                    }

                    return $this->render('organization_collection/_loan_changed_stream.html.twig', [
                        'puzzle_id' => $puzzle->puzzleId,
                        'puzzle_name' => $puzzle->puzzleName,
                        'collection_id' => $collection->id->toString(),
                        'loan' => $loan,
                        'who_added' => $this->whoAddedPuzzles->ofPuzzle($collection, $puzzle->puzzleId),
                        'times' => $this->getOrganizationLoanHistory->times($organizationId, $librarianId)[$puzzle->puzzleId] ?? 0,
                        'slug' => $organization->slug,
                        'message' => $message,
                        'type' => 'success',
                    ]);
                }

                $this->addFlash('success', $message);

                return $ask !== null
                    ? $this->redirectToRoute('borrow_request_detail', ['requestId' => $ask->requestId])
                    : $this->redirect($listUrl);
            } catch (PlayerNotFound) {
                $form->get('borrowerCode')->addError(new FormError($this->translator->trans('organization_collection.lend.unknown_code', ['%code%' => $data->borrowerCode])));
            } catch (OrganizationCollectionNotPossible $notPossible) {
                $refusal = 'warning';
                $form->addError(new FormError($this->refusedBecause($notPossible, $organizationId, $collection->id->toString(), $puzzle->puzzleId, $player->playerId, $librarianId, $request->request->has(self::MYSELF) ? null : new ClubLoanSeen($puzzle->puzzleId, $drawnWith))));
            }
        }

        if ($form->isSubmitted() && $inWindow === false) {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash($refusal, $error->getMessage());

                break;
            }

            return $this->redirect($listUrl);
        }

        // A refused form comes back into the window as it was (422, set by render())
        return $this->render('organization_collection/lend_modal.html.twig', [
            'form' => $form,
            'puzzle' => $puzzle,
            'collection_id' => $collection->id->toString(),
            'organization_name' => $organization->name,
            'player_id' => $player->playerId,
            'holder' => $this->getOrganizationCollectionLoans->whoHas($organizationId, $collection->id->toString(), $puzzle->puzzleId, $librarianId),
            // "Borrow it myself" picked nobody
            'picked' => match (true) {
                $request->request->has(self::MYSELF) => null,
                $ask !== null && $form->isSubmitted() === false => '#' . strtoupper((string) $ask->counterpartCode),
                default => $form->get('borrowerCode')->getViewData(),
            },
            'ask' => $ask,
            'lent_out_row' => $lentOutRow,
            'borrowers' => $this->getOrganizationBorrowers->before($organizationId, $player->playerId, $librarianId !== null ? $collection->id->toString() : null),
            'favorite_players' => $this->getFavoritePlayers->forPlayerId($player->playerId),
        ]);
    }

    /**
     * The open ask of this puzzle, for somebody who may read it - the rule is the request page's own
     */
    private function askFor(string $requestId, string $playerId, string $organizationId, string $puzzleId): null|BorrowRequestOverview
    {
        $ask = $requestId !== '' ? $this->getBorrowRequests->forViewer($requestId, $playerId) : null;

        return $ask !== null
            && $ask->organizationId === $organizationId
            && $ask->askerId !== $playerId
            && array_any($ask->items, static fn (BorrowRequestItemOverview $item): bool => $item->puzzleId === $puzzleId)
                ? $ask
                : null;
    }

    private function refusedBecause(OrganizationCollectionNotPossible $refusal, string $organizationId, string $collectionId, string $puzzleId, string $playerId, null|string $librarianId, null|ClubLoanSeen $seen): string
    {
        if ($refusal->reason !== OrganizationCollectionNotPossible::lentOutAlready()->reason) {
            return $this->translator->trans('organization_collection.refused.' . $refusal->reason);
        }

        $holder = $this->getOrganizationCollectionLoans->whoHas($organizationId, $collectionId, $puzzleId, $librarianId);

        // The window is drawn again with who has it now
        if ($seen !== null && $seen->state !== $holder?->state) {
            return $this->translator->trans('organization_collection.refused.changed_meanwhile');
        }

        return match (true) {
            $holder?->is($playerId) === true => $this->translator->trans('organization_collection.lend.you_have_it'),
            // Private to the librarian who asks (O23), or returned this very moment
            $holder?->name === null => $this->translator->trans('organization_collection.refused.lent_out'),
            default => $this->translator->trans('organization_collection.refused.lent_out_already', ['%name%' => $holder->name]),
        };
    }
}
