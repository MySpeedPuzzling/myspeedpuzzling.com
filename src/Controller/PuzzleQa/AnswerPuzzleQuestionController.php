<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleQa;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Exceptions\PuzzleQaRefused;
use SpeedPuzzling\Web\Message\AnswerPuzzleQuestion;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Value\PuzzleQaText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Twig\Environment;

/**
 * Post an answer (docs/features/home-feed/phase-5-puzzle-qa.md "The answer composer"): a stream re-renders the question's
 * body (focus to the new answer), every count of the puzzle on the page and the feed card's done state in place; without
 * the stream header a 303 back to the answers; an invalid text 422 with the typed text kept.
 */
final class AnswerPuzzleQuestionController extends AbstractController
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleQaWriteContext $context,
        readonly private GetPuzzleQa $getPuzzleQa,
        readonly private PuzzleQaResponder $responder,
        readonly private MessageBusInterface $messageBus,
        readonly private LoggerInterface $logger,
        readonly private Environment $twig,
        readonly private RateLimiterFactoryInterface $puzzleAnswerPerPlayerLimiter,
        readonly private RateLimiterFactoryInterface $puzzleAnswerPerPlayerDayLimiter,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle-qa/{questionId}/answer',
        name: 'puzzle_qa_answer',
        requirements: ['questionId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $questionId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $answerable = $this->context->answerableQuestion($questionId, $viewer->playerId) ?? throw new PuzzleQaNotWritable();
        $puzzleId = $answerable['puzzle_id'];
        $typed = $request->request->getString('text');
        $refuse = fn (string $error, int $status): Response => $this->refused($request, $questionId, $viewer->playerId, $typed, $error, $status);

        if ($this->isCsrfTokenValid('puzzle_qa', $request->request->getString('_token')) === false) {
            return $refuse('puzzle_qa.error.failed', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (PuzzleQaText::tryFrom($typed, PuzzleQaKind::Answer) === null) {
            return $refuse(PuzzleQaText::isTooLong($typed, PuzzleQaKind::Answer) ? 'puzzle_qa.error.too_long' : 'puzzle_qa.error.empty', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $playerKey = strtolower($viewer->playerId);

        if (
            $this->puzzleAnswerPerPlayerLimiter->create($playerKey)->consume()->isAccepted() === false
            || $this->puzzleAnswerPerPlayerDayLimiter->create($playerKey)->consume()->isAccepted() === false
        ) {
            $this->logger->info('Puzzle answer rate limit reached', ['player_id' => $viewer->playerId]);

            return $refuse('puzzle_qa.error.too_many', Response::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $this->messageBus->dispatch(new AnswerPuzzleQuestion(Uuid::uuid7()->toString(), $viewer->playerId, $questionId, $typed));
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();

            if ($refused instanceof PuzzleQaRefused) {
                return $refuse($refused->messageKey, $refused->messageKey === 'puzzle_qa.error.muted' ? Response::HTTP_FORBIDDEN : Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            throw $failed;
        }

        return $this->responder->changed($request, $puzzleId, strtolower($questionId), 'puzzle_qa.toast.answered', ['done_question' => strtolower($questionId)]);
    }

    private function refused(Request $request, string $questionId, string $viewerId, string $typed, string $error, int $status): Response
    {
        $page = $this->getPuzzleQa->question($questionId, $viewerId) ?? throw new PuzzleQaNotWritable();

        if (PuzzleQaResponder::wantsStream($request)) {
            $response = new Response($this->twig->render('puzzle_qa/_composer.stream.html.twig', [
                'page' => $page,
                'text' => $typed,
                'error' => $error,
            ]), $status);
            $response->headers->set('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');

            return PuzzleQaResponder::private($response);
        }

        return PuzzleQaResponder::private(new Response($this->twig->render('puzzle_qa/question.html.twig', [
            'page' => $page,
            'puzzle_id' => $page->question->puzzleId,
            'text' => $typed,
            'error' => $error,
        ]), $status));
    }
}
