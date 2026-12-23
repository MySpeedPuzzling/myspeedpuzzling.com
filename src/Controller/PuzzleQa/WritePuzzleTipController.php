<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleQa;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Exceptions\PuzzleQaRefused;
use SpeedPuzzling\Web\Message\WritePuzzleTip;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFormRenderer;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Value\PuzzleQaLanguage;
use SpeedPuzzling\Web\Value\PuzzleQaText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Add your tip" / "Edit your tip" (docs/features/home-feed/phase-5-puzzle-qa.md "Tip rule"): only a player who solved
 * the puzzle (a hint on the page, the decision in the handler); the form edits the player's live tip when there is one.
 */
final class WritePuzzleTipController extends AbstractController
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetPuzzleQaWriteContext $context,
        readonly private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        readonly private PuzzleQaFormRenderer $form,
        readonly private PuzzleQaResponder $responder,
        readonly private MessageBusInterface $messageBus,
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $puzzleTipPerPlayerLimiter,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle/{puzzleId}/tip',
        name: 'puzzle_qa_tip',
        requirements: ['puzzleId' => Requirement::UID_RFC4122],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        if ($this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            return $this->redirectToRoute('login');
        }

        if ($this->context->puzzleOpen($puzzleId) === false) {
            throw new PuzzleQaNotWritable();
        }

        try {
            $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        } catch (PuzzleNotFound) {
            throw new PuzzleQaNotWritable();
        }

        $kind = PuzzleQaKind::Tip;
        $action = $this->generateUrl('puzzle_qa_tip', ['puzzleId' => $puzzle->puzzleId]);
        $existingId = $this->context->liveTipOf($viewer->playerId, $puzzle->puzzleId);
        $existing = $existingId !== null ? $this->puzzleQaEntryRepository->get($existingId) : null;
        $typed = $request->isMethod('GET') ? ($existing->content ?? '') : $request->request->getString('text');
        $language = PuzzleQaLanguage::tryFrom($request->request->getString('language'), $viewer->country)
            ?? $existing->language ?? PuzzleQaLanguage::ofLocale($request->getLocale());
        $render = fn (null|string $error, int $status): Response => $this->form->render(
            $request,
            $kind,
            $puzzle,
            $action,
            $typed,
            $language,
            $viewer->country,
            $viewer->isPrivate,
            $error,
            $status,
            isEdit: $existing !== null,
        );

        $solved = $this->context->hasSolved($viewer->playerId, $puzzle->puzzleId);

        if ($request->isMethod('GET')) {
            return $render($solved ? null : 'puzzle_qa.error.tip_needs_solve', Response::HTTP_OK);
        }

        if ($this->isCsrfTokenValid('puzzle_qa', $request->request->getString('_token')) === false) {
            return $render('puzzle_qa.error.failed', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($solved === false) {
            return $render('puzzle_qa.error.tip_needs_solve', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (PuzzleQaText::tryFrom($typed, $kind) === null) {
            return $render(PuzzleQaText::isTooLong($typed, $kind) ? 'puzzle_qa.error.too_long' : 'puzzle_qa.error.empty', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->puzzleTipPerPlayerLimiter->create(strtolower($viewer->playerId))->consume()->isAccepted() === false) {
            $this->logger->info('Puzzle tip rate limit reached', ['player_id' => $viewer->playerId]);

            return $render('puzzle_qa.error.too_many', Response::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $this->messageBus->dispatch(new WritePuzzleTip(Uuid::uuid7()->toString(), $viewer->playerId, $puzzle->puzzleId, $typed, $language));
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();

            if ($refused instanceof PuzzleQaRefused) {
                return $render($refused->messageKey, $refused->messageKey === 'puzzle_qa.error.muted' ? Response::HTTP_FORBIDDEN : Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            throw $failed;
        }

        return $this->responder->changed($request, $puzzle->puzzleId, null, $existing !== null ? 'puzzle_qa.toast.tip_changed' : 'puzzle_qa.toast.tip_added', fromForm: true, tipId: $existing?->id->toString());
    }
}
