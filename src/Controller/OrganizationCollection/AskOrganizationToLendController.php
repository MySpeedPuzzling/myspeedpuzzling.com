<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\BorrowRequestLimitReached;
use SpeedPuzzling\Web\Exceptions\BorrowRequestTooLarge;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Query\GetBorrowCandidates;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\BorrowAskOutcome;
use SpeedPuzzling\Web\Value\BorrowAskSkipReason;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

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
        readonly private GetBorrowCandidates $getBorrowCandidates,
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
        // From the asker's wishlist (O29): they go back there
        $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'))?->path;

        if ($player !== null && $returnUrl !== null && $this->mayBeAsked($player->playerId, $collectionId, $puzzleId) === false) {
            return $this->noLongerPossible($request, $returnUrl);
        }

        $collection = $this->collectionRepository->get($collectionId);
        $organization = $collection->organization;

        if (
            $player === null
            || $organization === null
            || $this->collectionAccess->canView($collection->player->id->toString(), $collection->id->toString(), $collection->visibility, $organization->id->toString(), $organization->isPubliclyVisible()) === false
        ) {
            throw new CollectionNotFound();
        }

        $listUrl = $returnUrl ?? $this->generateUrl('collection_detail', ['collectionId' => $collection->id->toString()]);
        $organizationId = $organization->id->toString();

        // The team and the collection's librarians lend, they do not ask
        if ($this->collectionAccess->looksAfter($collection->id->toString(), $organizationId)) {
            return $this->redirect($listUrl);
        }

        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);

        if ($request->isMethod('POST')) {
            $inWindow = $request->headers->get('Turbo-Frame') === 'modal-frame';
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
                    // What the window said, not how the switch stands by now (O30)
                    librariansReadFrom: $request->request->getBoolean('librariansRead') ? [$collection->id->toString()] : [],
                ));
                /** @var BorrowAskOutcome $outcome */
                $outcome = $envelope->last(HandledStamp::class)?->getResult();

                $message = $this->translator->trans(match (true) {
                    $outcome->puzzlesAsked > 0 => 'organization_collection.ask.flash.sent',
                    $outcome->skippedFor(BorrowAskSkipReason::LentOut) > 0 => 'organization_collection.ask.flash.lent_out',
                    $outcome->skippedFor(BorrowAskSkipReason::AlreadyAsked) > 0 => 'organization_collection.ask.flash.already_asked',
                    default => 'organization_collection.ask.flash.unavailable',
                }, ['%organization%' => $organization->name]);

                if ($outcome->puzzlesAsked > 0) {
                    $this->addFlash('success', $message);

                    // The list under the window stays at the row, with its filters
                    if ($inWindow && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
                        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                        return $this->render('_refresh_in_place_stream.html.twig');
                    }

                    return $this->redirect($listUrl);
                }
            } catch (BorrowRequestLimitReached) {
                $message = $this->translator->trans('borrow_request.flash.limit_reached');

                // Later it goes through: what was typed stays
                if ($inWindow) {
                    return $this->window($puzzle, $collection, $organization->name, $sendId, $returnUrl, $note, $message);
                }
            } catch (BorrowRequestTooLarge) {
                $message = $this->translator->trans('borrow_request.flash.too_large');
            }

            return $this->notAsked($request, $message, $listUrl);
        }

        return $this->window($puzzle, $collection, $organization->name, Uuid::uuid7()->toString(), $returnUrl);
    }

    private function window(PuzzleOverview $puzzle, Collection $collection, string $organizationName, string $sendId, null|string $returnUrl, string $note = '', null|string $error = null): Response
    {
        return $this->render('organization_collection/ask_modal.html.twig', [
            'puzzle' => $puzzle,
            'collection_id' => $collection->id->toString(),
            'organization_name' => $organizationName,
            'librarians_read' => $collection->librariansAnswerRequests,
            'send_id' => $sendId,
            'return_url' => $returnUrl,
            'note' => $note,
            'error' => $error,
        ], new Response(status: $error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * The wishlist was opened a while ago: what may be asked for is read again, by the rule the handler asks as well
     */
    private function mayBeAsked(string $askerId, string $collectionId, string $puzzleId): bool
    {
        foreach ($this->getBorrowCandidates->fromOrganizations($askerId, [$puzzleId]) as $candidate) {
            if (in_array(strtolower($collectionId), $candidate->collectionIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One answer whatever the reason - private now, deleted, taken out, secret, never there: it names nothing and tells nobody
     * which of them it was
     */
    private function noLongerPossible(Request $request, string $returnUrl): Response
    {
        return $this->notAsked($request, $this->translator->trans('organization_collection.ask.flash.unavailable'), $returnUrl);
    }

    /**
     * Said in the window: the page under it stays where it is, and a warning at its top would not be seen
     */
    private function notAsked(Request $request, string $message, string $listUrl): Response
    {
        if ($request->isMethod('POST') && $request->headers->get('Turbo-Frame') !== 'modal-frame') {
            $this->addFlash('warning', $message);

            return $this->redirect($listUrl);
        }

        return $this->render('organization_collection/ask_unavailable_modal.html.twig', ['message' => $message]);
    }
}
