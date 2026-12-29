<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LendBorrow;

use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Exceptions\CannotLendToSelf;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\FormData\LendPuzzleFormData;
use SpeedPuzzling\Web\FormType\LendPuzzleFormType;
use SpeedPuzzling\Web\Message\LendPuzzleToPlayer;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetLentPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Services\LendBorrowParticipantParser;
use SpeedPuzzling\Web\Services\OwnedListGuard;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\WholeBoxLending;
use SpeedPuzzling\Web\Value\LendBorrowParticipant;
use SpeedPuzzling\Web\Value\MultiscanAction;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class LendPuzzleController extends AbstractController
{
    public function __construct(
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetLentPuzzles $getLentPuzzles,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private LendBorrowParticipantParser $participantParser,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private OwnedListGuard $ownedListGuard,
        readonly private WholeBoxLending $wholeBoxLending,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pujcit/{puzzleId}',
            'en' => '/en/lend/{puzzleId}',
            'es' => '/es/prestar/{puzzleId}',
            'ja' => '/ja/lend/{puzzleId}',
            'fr' => '/fr/preter/{puzzleId}',
            'de' => '/de/verleihen/{puzzleId}',
        ],
        name: 'lend_puzzle',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $puzzleId,
    ): Response {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertVisible($puzzleId);

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $this->ownedListGuard->assertHoldsOwnPuzzles($request->request->getString('collection_id', $request->query->getString('collection_id')));

        $puzzle = $this->getPuzzleOverview->byId($puzzleId);

        $isAlreadyLent = $this->getLentPuzzles->isPuzzleLentByOwner($loggedPlayer->playerId, $puzzleId);

        $formData = new LendPuzzleFormData();
        // "Lend to …" on an answered borrow request names who asked (docs/features/wishlist-availability.md)
        $borrowerCode = $request->query->getString('borrower');
        if ($request->isMethod('GET') && preg_match('/^#?[a-z0-9_-]{1,64}$/i', $borrowerCode) === 1) {
            $formData->borrowerCode = '#' . ltrim($borrowerCode, '#');
        }
        $form = $this->createForm(LendPuzzleFormType::class, $formData);
        $form->handleRequest($request);

        // Handle POST - lend puzzle
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$loggedPlayer->activeMembership) {
                // The members' notice stands in place of the form (a flash is lost behind the window)
                $form->addError(new FormError($this->translator->trans('lend_borrow.membership_required.message')));

                return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyLent);
            }

            /** @var LendPuzzleFormData $formData */
            $formData = $form->getData();

            assert($formData->borrowerCode !== null);

            try {
                $borrower = $this->participantParser->parse($formData->borrowerCode, $loggedPlayer->playerId);
            } catch (CannotLendToSelf) {
                $form->get('borrowerCode')->addError(new FormError($this->translator->trans('lend_borrow.flash.cannot_lend_to_self')));

                return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyLent);
            } catch (PlayerNotFound) {
                $form->get('borrowerCode')->addError(new FormError($this->translator->trans('lend_borrow.flash.player_not_found')));

                return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyLent);
            }

            $boxId = $request->request->getString('box');

            if ($boxId !== '') {
                $answer = $this->lendBox($request, $puzzleId, $boxId, $loggedPlayer->playerId, $borrower, $formData->notes);

                if ($answer === null) {
                    // Never the one puzzle instead: the box was undone, or somebody has its puzzles meanwhile
                    $form->addError(new FormError($this->translator->trans('lend_borrow.box.changed')));

                    return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyLent);
                }

                return $answer;
            }

            $borrowerPlayerId = $borrower->playerId;
            $borrowerName = $borrower->playerName;

            $this->messageBus->dispatch(new LendPuzzleToPlayer(
                ownerPlayerId: $loggedPlayer->playerId,
                puzzleId: $puzzleId,
                borrowerPlayerId: $borrowerPlayerId,
                borrowerName: $borrowerName,
                notes: $formData->notes,
            ));

            // From the window only: Turbo asks for a stream on every form, and the full page answered with one stays on its
            // filled-in form (.claude/rules/frontend.md) - it is redirected below
            if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);
                $context = $request->request->getString('context', 'detail');

                $templateParams = [
                    'puzzle_id' => $puzzleId,
                    'puzzle_statuses' => $puzzleStatuses,
                    'action' => 'lent',
                    'message' => $this->translator->trans('lend_borrow.flash.lent'),
                    'context' => $context,
                    // Note: logged_user is provided by Twig global (RetrieveLoggedUserProfile service)
                ];

                // For collection-detail context, fetch the collection item for full card replacement
                if ($context === 'collection-detail') {
                    $collectionId = $request->request->getString('collection_id');
                    // Handle __system_collection__ marker - treat as null (system collection)
                    $collectionIdForQuery = ($collectionId !== '' && $collectionId !== '__system_collection__') ? $collectionId : null;

                    $collectionItem = $this->getCollectionItems->getByPuzzleIdAndPlayerId(
                        $puzzleId,
                        $loggedPlayer->playerId,
                        $collectionIdForQuery,
                    );

                    $templateParams['item'] = $collectionItem;
                    $templateParams['collection_id'] = $collectionId;
                } elseif ($context === 'unsolved-detail') {
                    // For unsolved-detail context: user is always owner (only owners can lend)
                    // Fetch unsolved item for card replacement to show lent badge
                    $templateParams['is_owner'] = true;

                    $unsolvedItem = $this->getUnsolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    if ($unsolvedItem !== null) {
                        $templateParams['item'] = $unsolvedItem;
                    }
                } elseif ($context === 'solved-detail') {
                    // For solved-detail context: user is always owner (only owners can lend)
                    // Fetch solved item for card replacement to show lent badge
                    $templateParams['is_owner'] = true;

                    $solvedItem = $this->getPlayerSolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    if ($solvedItem !== null) {
                        $templateParams['item'] = $solvedItem;
                    }
                }

                return $this->render('lend-borrow/_stream.html.twig', $templateParams);
            }

            // The full page: redirect with flash message
            $this->addFlash('success', $this->translator->trans('lend_borrow.flash.lent'));

            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
        }

        return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyLent);
    }

    /**
     * The whole box instead of one puzzle: the page behind the window is drawn again, any of its cards may be from the box
     *
     * @return null|Response null = nothing was lent, the form says so
     */
    private function lendBox(Request $request, string $puzzleId, string $boxId, string $playerId, LendBorrowParticipant $borrower, null|string $notes): null|Response
    {
        $context = $request->request->getString('context');
        $loan = WholeBoxLending::chosen($this->wholeBoxLending->offered(MultiscanAction::Lend, $playerId, $puzzleId, $context), $boxId);
        $done = $loan?->isPossible() === true ? $this->wholeBoxLending->lend($playerId, $loan, $borrower, $notes) : null;

        if ($done === null) {
            return null;
        }

        $this->addFlash('success', $done);

        if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('collections/_refresh_stream.html.twig');
        }

        return $context === WholeBoxLending::FROM_BOX
            ? $this->redirectToRoute('puzzle_box', ['boxId' => $boxId])
            : $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
    }

    /**
     * The form, in the window or on its own page
     *
     * @param FormInterface<LendPuzzleFormData> $form
     */
    private function window(Request $request, PuzzleOverview $puzzle, FormInterface $form, PlayerProfile $player, bool $isAlreadyLent): Response
    {
        $context = $request->request->getString('context', $request->query->getString('context', 'detail'));
        $boxId = $request->request->getString('box', $request->query->getString('box'));
        $boxLoans = $player->activeMembership ? $this->wholeBoxLending->offered(MultiscanAction::Lend, $player->playerId, $puzzle->puzzleId, $context) : [];
        $templateParams = [
            'puzzle' => $puzzle,
            'form' => $form,
            'is_already_lent' => $isAlreadyLent,
            // A refused form sends them itself
            'context' => $context,
            'collection_id' => $request->request->getString('collection_id', $request->query->getString('collection_id')),
            'box_id' => $boxId,
            'box_loans' => $boxLoans,
            'chosen_loan' => WholeBoxLending::chosen($boxLoans, $boxId),
        ];

        // Turbo Frame request - return frame content only
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('lend-borrow/lend_modal.html.twig', $templateParams);
        }

        // Non-Turbo request: return full page for progressive enhancement
        return $this->render('lend-borrow/lend.html.twig', $templateParams);
    }
}
