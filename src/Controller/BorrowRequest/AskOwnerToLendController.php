<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\BorrowRequest;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\BorrowRequestLimitReached;
use SpeedPuzzling\Web\Exceptions\BorrowRequestTooLarge;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Services\BorrowRequest\ResolveBorrowableFromOwner;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\BorrowAskOutcome;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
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
 * "Ask to borrow" on a card of a favorite's collection page (docs/features/wishlist-availability.md "From a favorite's
 * collection"): the borrow request of the wishlist, for one puzzle, without wishing for it first. Free for everybody.
 *
 * Whatever keeps the viewer from asking (no favorite, a block, a collection they may not see, a puzzle that is not
 * there, lent out) gives one and the same answer, so none of it can be told apart.
 */
final class AskOwnerToLendController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private ResolveBorrowableFromOwner $resolveBorrowableFromOwner,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pujcit-si-od/{playerId}/{puzzleId}',
            'en' => '/en/borrow-from/{playerId}/{puzzleId}',
            'es' => '/es/pedir-prestado-a/{playerId}/{puzzleId}',
            'ja' => '/ja/borrow-from/{playerId}/{puzzleId}',
            'fr' => '/fr/emprunter-a/{playerId}/{puzzleId}',
            'de' => '/de/ausleihen-von/{playerId}/{puzzleId}',
        ],
        name: 'ask_owner_to_lend',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $playerId, string $puzzleId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            throw $this->createAccessDeniedException();
        }

        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        $playerId = strtolower($playerId);
        $inModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        $borrowable = $this->resolveBorrowableFromOwner->forViewer($viewer, $playerId, [$puzzle->puzzleId]);
        $mayAsk = $borrowable !== null && $borrowable->mayAskFor($puzzle->puzzleId);

        // The owner is named only to somebody who may ask them, or as their open ask names them (by code once private)
        $asked = $borrowable?->askedFor($puzzle->puzzleId);
        $ownerName = $asked?->ownerDisplayName();

        if ($mayAsk) {
            $owner = $this->getPlayerProfile->byId($playerId);
            $ownerName = PlayerDisplayName::of($owner->playerName, $owner->code);
        }

        $view = $inModal ? 'borrow_requests/ask_owner_modal.html.twig' : 'borrow_requests/ask_owner.html.twig';
        $form = [
            'puzzle' => $puzzle,
            'owner_id' => $playerId,
            'owner_name' => $ownerName,
            'may_ask' => $mayAsk,
            'asked' => $asked,
            'note' => '',
            'refused' => null,
        ];

        if ($request->isMethod('GET')) {
            return $this->render($view, [...$form, 'send_id' => Uuid::uuid7()->toString()]);
        }

        $sendId = $request->request->getString('sendId');

        if ($this->isCsrfTokenValid(SendBorrowRequestsController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false || Uuid::isValid($sendId) === false) {
            throw $this->createAccessDeniedException();
        }

        $sent = false;
        $refused = null;
        $message = $this->translator->trans('borrow_request.from_collection.unavailable');

        // A resent form finds the request it made already (the send id), so it goes to the handler too
        if ($ownerName !== null) {
            $note = trim(mb_substr($request->request->getString('note'), 0, 200));

            try {
                $outcome = $this->messageBus->dispatch(new AskToBorrowPuzzles(
                    sendId: $sendId,
                    askerId: $viewer->playerId,
                    puzzlesByOwner: [$playerId => [$puzzle->puzzleId]],
                    notes: [$playerId => $note !== '' ? $note : null],
                ))->last(HandledStamp::class)?->getResult();
                assert($outcome instanceof BorrowAskOutcome);

                if ($outcome->puzzlesAsked > 0) {
                    $sent = true;
                    $message = $this->translator->trans('borrow_request.from_collection.sent', ['%name%' => $ownerName]);
                } elseif ($asked !== null) {
                    $message = $this->translator->trans('borrow_request.from_collection.already_asked', ['%name%' => $ownerName]);
                }
            } catch (BorrowRequestLimitReached) {
                $message = $refused = $this->translator->trans('borrow_request.flash.limit_reached');
            } catch (BorrowRequestTooLarge) {
                $message = $refused = $this->translator->trans('borrow_request.flash.too_large');
            }

            // It can be sent later: the form stays, with the note
            if ($refused !== null && $mayAsk) {
                return $this->render(
                    $view,
                    [...$form, 'send_id' => $sendId, 'note' => $note, 'refused' => $refused],
                    new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }
        }

        // A stream only for the modal (.claude/rules/frontend.md): the page behind keeps its place and filters
        if ($inModal && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('borrow_requests/_ask_owner_stream.html.twig', [
                'puzzle_id' => $puzzle->puzzleId,
                'borrowable' => $this->resolveBorrowableFromOwner->forViewer($viewer, $playerId, [$puzzle->puzzleId]),
                'message' => $message,
                'message_type' => $sent ? 'success' : 'warning',
            ]);
        }

        $this->addFlash($sent ? 'success' : 'warning', $message);

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzle->puzzleId]);
    }
}
