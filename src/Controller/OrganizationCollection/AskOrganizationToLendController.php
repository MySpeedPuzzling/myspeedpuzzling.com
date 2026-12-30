<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\BorrowRequestLimitReached;
use SpeedPuzzling\Web\Exceptions\BorrowRequestTooLarge;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\BorrowAskOutcome;
use SpeedPuzzling\Web\Value\BorrowAskSkipReason;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Ask to borrow" on an organization's collection (docs/features/collections/organization-collections.md O14): a
 * signed-in visitor outside the team asks the club to lend a puzzle - the existing borrow request
 * (AskToBorrowPuzzles), sent to the organization and read by its whole team. Free for everybody. Nobody learns who is
 * on the team: the answer comes from the organization.
 */
final class AskOrganizationToLendController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'organization_collection_ask';

    public function __construct(
        readonly private CollectionRepository $collectionRepository,
        readonly private CollectionAccess $collectionAccess,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}/pujcit-si/{puzzleId}',
            'en' => '/en/collection/{collectionId}/ask-to-borrow/{puzzleId}',
            'es' => '/es/coleccion/{collectionId}/pedir-prestado/{puzzleId}',
            'ja' => '/ja/collection/{collectionId}/ask-to-borrow/{puzzleId}',
            'fr' => '/fr/collection/{collectionId}/demander-a-emprunter/{puzzleId}',
            'de' => '/de/sammlung/{collectionId}/ausleihen-fragen/{puzzleId}',
        ],
        name: 'organization_collection_ask',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId, string $puzzleId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $collection = $this->collectionRepository->get($collectionId);
        $organization = $collection->organization;

        if (
            $player === null
            || $organization === null
            || $this->collectionAccess->canView($collection->player->id->toString(), $collection->id->toString(), $collection->visibility, $organization->id->toString(), $organization->isPubliclyVisible()) === false
        ) {
            throw new CollectionNotFound();
        }

        $listUrl = $this->generateUrl('collection_detail', ['collectionId' => $collection->id->toString()]);
        $organizationId = $organization->id->toString();

        // The team and the collection's librarians lend, they do not ask
        if ($this->collectionAccess->looksAfter($collection->id->toString(), $organizationId)) {
            return $this->redirect($listUrl);
        }

        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);

        if ($request->isMethod('POST')) {
            $sendId = $request->request->getString('sendId');

            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false || Uuid::isValid($sendId) === false) {
                throw $this->createAccessDeniedException();
            }

            $note = trim(mb_substr($request->request->getString('note'), 0, 200));

            try {
                $envelope = $this->messageBus->dispatch(new AskToBorrowPuzzles(
                    sendId: $sendId,
                    askerId: $player->playerId,
                    puzzlesByOwner: [],
                    puzzlesByOrganization: [$organizationId => [$puzzle->puzzleId]],
                    organizationNotes: [$organizationId => $note !== '' ? $note : null],
                    collections: [$puzzle->puzzleId => $collection->id->toString()],
                ));
                /** @var BorrowAskOutcome $outcome */
                $outcome = $envelope->last(HandledStamp::class)?->getResult();

                $this->addFlash(
                    $outcome->puzzlesAsked > 0 ? 'success' : 'warning',
                    $this->translator->trans(match (true) {
                        $outcome->puzzlesAsked > 0 => 'organization_collection.ask.flash.sent',
                        $outcome->skippedFor(BorrowAskSkipReason::LentOut) > 0 => 'organization_collection.ask.flash.lent_out',
                        $outcome->skippedFor(BorrowAskSkipReason::AlreadyAsked) > 0 => 'organization_collection.ask.flash.already_asked',
                        default => 'organization_collection.ask.flash.unavailable',
                    }, ['%organization%' => $organization->name]),
                );
            } catch (BorrowRequestLimitReached) {
                $this->addFlash('warning', $this->translator->trans('borrow_request.flash.limit_reached'));
            } catch (BorrowRequestTooLarge) {
                $this->addFlash('warning', $this->translator->trans('borrow_request.flash.too_large'));
            }

            return $this->redirect($listUrl);
        }

        return $this->render('organization_collection/ask_modal.html.twig', [
            'puzzle' => $puzzle,
            'collection_id' => $collection->id->toString(),
            'organization_name' => $organization->name,
            'send_id' => Uuid::uuid7()->toString(),
        ]);
    }
}
