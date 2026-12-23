<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleQa;

use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Message\MarkPuzzleQaHelpful;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Helpful" on or off (D-helpful): the stream morphs the section, the question body and the tip's row on the Q&A page, so the toggle keeps its focus.
 * Over the limit the toggle simply stays as it was (logged `info`).
 */
final class MarkPuzzleQaHelpfulController extends AbstractController
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleQa $getPuzzleQa,
        readonly private PuzzleQaResponder $responder,
        readonly private MessageBusInterface $messageBus,
        readonly private RateLimiterFactoryInterface $puzzleQaHelpfulLimiter,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle-qa/{entryId}/helpful',
        name: 'puzzle_qa_helpful',
        requirements: ['entryId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $entryId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $location = $this->getPuzzleQa->locate($entryId) ?? throw new PuzzleQaNotWritable();

        if (
            $this->isCsrfTokenValid('puzzle_qa', $request->request->getString('_token'))
            && $this->puzzleQaHelpfulLimiter->create(strtolower($viewer->playerId))->consume()->isAccepted()
        ) {
            $this->messageBus->dispatch(new MarkPuzzleQaHelpful(strtolower($entryId), $viewer->playerId, $request->request->getBoolean('on')));
        }

        return $this->responder->changed($request, $location['puzzle_id'], $location['question_id'], null, tipId: $entryId);
    }
}
