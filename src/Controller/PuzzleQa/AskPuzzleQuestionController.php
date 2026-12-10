<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleQa;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Exceptions\PuzzleQaRefused;
use SpeedPuzzling\Web\Message\AskPuzzleQuestion;
use SpeedPuzzling\Web\Message\RoutePuzzleQuestion;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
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
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Ask a question" (docs/features/home-feed/phase-5-puzzle-qa.md "Asking and tipping", D-wave1). The POST makes two
 * dispatches: the question (its own transaction - committed when dispatch() returns), then routing wave 1 (not routed:
 * handled at once in a transaction of its own). A routing failure never loses the question: it is logged and the wave
 * goes to `async`; the asker's state line then says "Finding puzzlers who solved it…" until it ran.
 */
final class AskPuzzleQuestionController extends AbstractController
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetPuzzleQaWriteContext $context,
        readonly private GetPuzzleQa $getPuzzleQa,
        readonly private PuzzleQaFormRenderer $form,
        readonly private PuzzleQaResponder $responder,
        readonly private MessageBusInterface $messageBus,
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $puzzleQuestionPerPlayerLimiter,
        readonly private RateLimiterFactoryInterface $puzzleQuestionPerPlayerWeekLimiter,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle/{puzzleId}/questions/ask',
        name: 'puzzle_qa_ask',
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

        $kind = PuzzleQaKind::Question;
        $action = $this->generateUrl('puzzle_qa_ask', ['puzzleId' => $puzzle->puzzleId]);
        $typed = $request->request->getString('text');
        $language = PuzzleQaLanguage::tryFrom($request->request->getString('language'), $viewer->country)
            ?? PuzzleQaLanguage::ofLocale($request->getLocale());
        $section = $this->getPuzzleQa->sectionOf($puzzle->puzzleId, $viewer->playerId, $language);
        $render = fn (null|string $error, int $status, null|string $openQuestionId = null): Response => $this->form->render(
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
            $section,
            openQuestionId: $openQuestionId,
        );

        $openQuestionId = $this->context->openQuestionOf($viewer->playerId, $puzzle->puzzleId);

        if ($request->isMethod('GET')) {
            return $render($openQuestionId !== null ? 'puzzle_qa.error.open_question' : null, Response::HTTP_OK, $openQuestionId);
        }

        if ($this->isCsrfTokenValid('puzzle_qa', $request->request->getString('_token')) === false) {
            return $render('puzzle_qa.error.failed', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (PuzzleQaText::tryFrom($typed, $kind) === null) {
            return $render(PuzzleQaText::isTooLong($typed, $kind) ? 'puzzle_qa.error.too_long' : 'puzzle_qa.error.empty', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($openQuestionId !== null) {
            return $render('puzzle_qa.error.open_question', Response::HTTP_UNPROCESSABLE_ENTITY, $openQuestionId);
        }

        $playerKey = strtolower($viewer->playerId);

        if (
            $this->puzzleQuestionPerPlayerLimiter->create($playerKey)->consume()->isAccepted() === false
            || $this->puzzleQuestionPerPlayerWeekLimiter->create($playerKey)->consume()->isAccepted() === false
        ) {
            $this->logger->info('Puzzle question rate limit reached', ['player_id' => $viewer->playerId]);

            return $render('puzzle_qa.error.too_many', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $questionId = Uuid::uuid7()->toString();

        try {
            $this->messageBus->dispatch(new AskPuzzleQuestion($questionId, $viewer->playerId, $puzzle->puzzleId, $typed, $language));
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();

            if ($refused instanceof PuzzleQaRefused) {
                return $render($refused->messageKey, $refused->messageKey === 'puzzle_qa.error.muted' ? Response::HTTP_FORBIDDEN : Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            throw $failed;
        } catch (PuzzleQaRefused $refused) {
            return $render($refused->messageKey, $refused->messageKey === 'puzzle_qa.error.muted' ? Response::HTTP_FORBIDDEN : Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $wave = new RoutePuzzleQuestion($questionId, 1);

        try {
            $this->messageBus->dispatch($wave);
        } catch (HandlerFailedException $failed) {
            $this->logger->warning('Routing a puzzle question failed - wave 1 queued again', ['exception' => $failed, 'question_id' => $questionId]);
            $this->messageBus->dispatch($wave, [new TransportNamesStamp(['async'])]);
        }

        return $this->responder->changed($request, $puzzle->puzzleId, null, 'puzzle_qa.toast.asked', fromForm: true);
    }
}
