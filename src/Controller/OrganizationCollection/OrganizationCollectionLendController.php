<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\FormData\LendPuzzleFormData;
use SpeedPuzzling\Web\FormType\LendPuzzleFormType;
use SpeedPuzzling\Web\Message\LendOrganizationPuzzles;
use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Security\CollectionVoter;
use SpeedPuzzling\Web\Services\LendBorrowParticipantParser;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A team member or a librarian of the collection (O23) lends a puzzle of an organization's collection - a club loan (organization-collections.md O7). Free,
 * the same form as a player's own lend; the club's loan is listed on the collection page for the team. The lender is the
 * club, so the team member may borrow it themselves ("Borrow it myself", O20).
 */
final class OrganizationCollectionLendController extends AbstractController
{
    public const string MYSELF = 'borrow_myself';

    public function __construct(
        readonly private CollectionRepository $collectionRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private LendBorrowParticipantParser $participantParser,
        readonly private GetFavoritePlayers $getFavoritePlayers,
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

        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        $listUrl = $this->generateUrl('collection_detail', ['collectionId' => $collection->id->toString()]);

        // A librarian is told less of who has it than the team (O23)
        $librarianId = $this->isGranted(CollectionVoter::GOVERN, $collection) ? null : $player->playerId;

        $form = $this->createForm(LendPuzzleFormType::class, new LendPuzzleFormData());

        // "Borrow it myself": the team member stands in for whatever the picker holds
        if ($request->request->has(self::MYSELF)) {
            $request->request->set($form->getName(), [
                ...$request->request->all($form->getName()),
                'borrowerCode' => '#' . $player->code,
            ]);
        }

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var LendPuzzleFormData $data */
            $data = $form->getData();
            assert($data->borrowerCode !== null);

            try {
                $borrower = $this->participantParser->parseAnybody($data->borrowerCode);

                $this->messageBus->dispatch(new LendOrganizationPuzzles(
                    actingPlayerId: $player->playerId,
                    organizationId: $organization->id->toString(),
                    puzzleIds: [$puzzle->puzzleId],
                    borrowerPlayerId: $borrower->playerId,
                    borrowerName: $borrower->playerName,
                    notes: $data->notes,
                    collectionId: $collection->id->toString(),
                ));
                $this->addFlash('success', $borrower->playerId === $player->playerId
                    ? $this->translator->trans('organization_collection.lend.borrowed_flash', ['%organization%' => $organization->name])
                    : $this->translator->trans('lend_borrow.flash.lent'));
            } catch (PlayerNotFound) {
                $this->addFlash('danger', $this->translator->trans('lend_borrow.flash.player_not_found'));
            } catch (OrganizationCollectionNotPossible $refusal) {
                $isOut = $refusal->reason === OrganizationCollectionNotPossible::lentOutAlready()->reason;
                $holder = $isOut
                    ? $this->getOrganizationCollectionLoans->whoHas($organization->id->toString(), $collection->id->toString(), $puzzle->puzzleId, $librarianId)
                    : null;
                $this->addFlash('warning', match (true) {
                    $isOut === false => $this->translator->trans('organization_collection.refused.' . $refusal->reason),
                    $holder?->is($player->playerId) === true => $this->translator->trans('organization_collection.lend.you_have_it'),
                    // Private to the librarian who asks (O23), or returned this very moment
                    $holder?->name === null => $this->translator->trans('organization_collection.refused.lent_out'),
                    default => $this->translator->trans('organization_collection.refused.lent_out_already', ['%name%' => $holder->name]),
                });
            }

            return $this->redirect($listUrl);
        }

        // The form leaves the modal for the whole page (data-turbo-frame="_top"): a refusal comes back as a message on it
        if ($form->isSubmitted()) {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash('danger', $error->getMessage());

                break;
            }

            return $this->redirect($listUrl);
        }

        return $this->render('organization_collection/lend_modal.html.twig', [
            'form' => $form,
            'puzzle' => $puzzle,
            'collection_id' => $collection->id->toString(),
            'organization_name' => $organization->name,
            'player_id' => $player->playerId,
            'holder' => $this->getOrganizationCollectionLoans->whoHas($organization->id->toString(), $collection->id->toString(), $puzzle->puzzleId, $librarianId),
            'favorite_players' => $this->getFavoritePlayers->forPlayerId($player->playerId),
        ]);
    }
}
