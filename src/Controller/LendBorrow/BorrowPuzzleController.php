<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LendBorrow;

use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Exceptions\CannotLendToSelf;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\FormData\BorrowPuzzleFormData;
use SpeedPuzzling\Web\FormType\BorrowPuzzleFormType;
use SpeedPuzzling\Web\Message\BorrowPuzzleFromPlayer;
use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Services\LendBorrowParticipantParser;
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

final class BorrowPuzzleController extends AbstractController
{
    public function __construct(
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetBorrowedPuzzles $getBorrowedPuzzles,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private LendBorrowParticipantParser $participantParser,
        readonly private GetWishListItems $getWishListItems,
        readonly private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private WholeBoxLending $wholeBoxLending,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/vypujcit/{puzzleId}',
            'en' => '/en/borrow/{puzzleId}',
            'es' => '/es/tomar-prestado/{puzzleId}',
            'ja' => '/ja/borrow/{puzzleId}',
            'fr' => '/fr/emprunter/{puzzleId}',
            'de' => '/de/ausleihen/{puzzleId}',
        ],
        name: 'borrow_puzzle',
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

        $puzzle = $this->getPuzzleOverview->byId($puzzleId);

        $isAlreadyBorrowed = $this->getBorrowedPuzzles->isPuzzleBorrowedByHolder($loggedPlayer->playerId, $puzzleId);

        $formData = new BorrowPuzzleFormData();
        // "I've got it" on an answered borrow request names who lent it (docs/features/wishlist-availability.md)
        $ownerCode = $request->query->getString('owner');
        if ($request->isMethod('GET') && preg_match('/^#?[a-z0-9_-]{1,64}$/i', $ownerCode) === 1) {
            $formData->ownerCode = '#' . ltrim($ownerCode, '#');
        }
        $form = $this->createForm(BorrowPuzzleFormType::class, $formData);
        $form->handleRequest($request);

        // Handle POST - borrow puzzle
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$loggedPlayer->activeMembership) {
                // The members' notice stands in place of the form (a flash is lost behind the window)
                $form->addError(new FormError($this->translator->trans('lend_borrow.membership_required.message')));

                return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyBorrowed);
            }

            /** @var BorrowPuzzleFormData $formData */
            $formData = $form->getData();

            assert($formData->ownerCode !== null);

            try {
                $owner = $this->participantParser->parse($formData->ownerCode, $loggedPlayer->playerId);
            } catch (CannotLendToSelf) {
                $form->get('ownerCode')->addError(new FormError($this->translator->trans('lend_borrow.flash.cannot_borrow_from_self')));

                return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyBorrowed);
            } catch (PlayerNotFound) {
                $form->get('ownerCode')->addError(new FormError($this->translator->trans('lend_borrow.flash.player_not_found')));

                return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyBorrowed);
            }

            $boxId = $request->request->getString('box');

            if ($boxId !== '') {
                $answer = $this->borrowBox($request, $puzzleId, $boxId, $loggedPlayer->playerId, $owner, $formData->notes);

                if ($answer === null) {
                    // Never the one puzzle instead: the box was undone, or somebody has its puzzles meanwhile
                    $form->addError(new FormError($this->translator->trans('lend_borrow.box.not_borrowed')));

                    return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyBorrowed);
                }

                return $answer;
            }

            $ownerPlayerId = $owner->playerId;
            $ownerName = $owner->playerName;

            $this->messageBus->dispatch(new BorrowPuzzleFromPlayer(
                borrowerPlayerId: $loggedPlayer->playerId,
                puzzleId: $puzzleId,
                ownerPlayerId: $ownerPlayerId,
                ownerName: $ownerName,
                notes: $formData->notes,
            ));

            // From the window only: Turbo asks for a stream on every form, and the full page answered with one stays on its
            // filled-in form (.claude/rules/frontend.md) - it is redirected below
            if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                $context = $request->request->getString('context', 'detail');
                $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);

                $templateParams = [
                    'puzzle_id' => $puzzleId,
                    'puzzle_statuses' => $puzzleStatuses,
                    'action' => 'borrowed',
                    'message' => $this->translator->trans('lend_borrow.flash.borrowed'),
                    'context' => $context,
                    // Note: logged_user is provided by Twig global (RetrieveLoggedUserProfile service)
                ];

                // For list context (from wishlist page), fetch remaining count
                if ($context === 'list') {
                    $templateParams['remaining_count'] = $this->getWishListItems->countByPlayerId($loggedPlayer->playerId);
                } elseif ($context === 'collection-detail') {
                    // Collection page: the whole card is replaced, with its new "borrowed" badge
                    $collectionId = $request->request->getString('collection_id');
                    // __system_collection__ marks the system collection - null in the query
                    $collectionIdForQuery = ($collectionId !== '' && $collectionId !== '__system_collection__') ? $collectionId : null;

                    $templateParams['item'] = $this->getCollectionItems->getByPuzzleIdAndPlayerId(
                        $puzzleId,
                        $loggedPlayer->playerId,
                        $collectionIdForQuery,
                    );
                    $templateParams['collection_id'] = $collectionId;
                } elseif ($context === 'unsolved-detail') {
                    // For unsolved-detail context: user is owner (tracking borrow source)
                    // Fetch unsolved item for card replacement with updated badges
                    $templateParams['is_owner'] = true;

                    $unsolvedItem = $this->getUnsolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    if ($unsolvedItem !== null) {
                        $templateParams['item'] = $unsolvedItem;
                    }
                } elseif ($context === 'solved-detail') {
                    // For solved-detail context: user is owner (tracking borrow source)
                    // Fetch solved item for card replacement with updated badges
                    $templateParams['is_owner'] = true;

                    $solvedItem = $this->getPlayerSolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    if ($solvedItem !== null) {
                        $templateParams['item'] = $solvedItem;
                    }
                }

                return $this->render('lend-borrow/_stream.html.twig', $templateParams);
            }

            // The full page: redirect with flash message
            $this->addFlash('success', $this->translator->trans('lend_borrow.flash.borrowed'));

            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
        }

        return $this->window($request, $puzzle, $form, $loggedPlayer, $isAlreadyBorrowed);
    }

    /**
     * The whole box instead of one puzzle: the page behind the window is drawn again, any of its cards may be from the box
     *
     * @return null|Response null = nothing was borrowed, the form says so
     */
    private function borrowBox(Request $request, string $puzzleId, string $boxId, string $playerId, LendBorrowParticipant $owner, null|string $notes): null|Response
    {
        $context = $request->request->getString('context');
        $loan = WholeBoxLending::chosen($this->wholeBoxLending->offered(MultiscanAction::Borrow, $playerId, $puzzleId, $context), $boxId);
        $done = $loan?->isPossible() === true ? $this->wholeBoxLending->borrow($playerId, $loan, $owner, $notes) : null;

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
     * @param FormInterface<BorrowPuzzleFormData> $form
     */
    private function window(Request $request, PuzzleOverview $puzzle, FormInterface $form, PlayerProfile $player, bool $isAlreadyBorrowed): Response
    {
        $context = $request->request->getString('context', $request->query->getString('context', 'detail'));
        $boxId = $request->request->getString('box', $request->query->getString('box'));
        $boxLoans = $player->activeMembership ? $this->wholeBoxLending->offered(MultiscanAction::Borrow, $player->playerId, $puzzle->puzzleId, $context) : [];
        $templateParams = [
            'puzzle' => $puzzle,
            'form' => $form,
            'is_already_borrowed' => $isAlreadyBorrowed,
            // A refused form sends them itself
            'context' => $context,
            'collection_id' => $request->request->getString('collection_id', $request->query->getString('collection_id')),
            'box_id' => $boxId,
            'box_loans' => $boxLoans,
            'chosen_loan' => WholeBoxLending::chosen($boxLoans, $boxId),
        ];

        // Turbo Frame request - return frame content only
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('lend-borrow/borrow_modal.html.twig', $templateParams);
        }

        // Non-Turbo request: return full page for progressive enhancement
        return $this->render('lend-borrow/borrow.html.twig', $templateParams);
    }
}
