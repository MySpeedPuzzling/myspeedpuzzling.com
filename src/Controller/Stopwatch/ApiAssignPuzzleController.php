<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyFinished;
use SpeedPuzzling\Web\Message\AssignStopwatchPuzzle;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Which puzzle is this?" on the stopwatch page: {"puzzleId": "…"} picks or changes the puzzle, {"puzzleId": null} takes
 * it off. Any time before the time is saved, running or stopped.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ApiAssignPuzzleController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/api/stopwatch/{stopwatchId}/puzzle',
        name: 'api_stopwatch_assign_puzzle',
        methods: ['POST'],
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, string $stopwatchId, Request $request): JsonResponse
    {
        /** @var mixed $data */
        $data = json_decode($request->getContent(), true);
        $puzzleId = is_array($data) ? ($data['puzzleId'] ?? null) : null;

        if (Uuid::isValid($stopwatchId) === false || ($puzzleId !== null && (is_string($puzzleId) === false || Uuid::isValid($puzzleId) === false))) {
            return new JsonResponse(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->messageBus->dispatch(
                new AssignStopwatchPuzzle(
                    Uuid::fromString($stopwatchId),
                    $user->getUserIdentifier(),
                    $puzzleId,
                ),
            );
        } catch (HandlerFailedException $handlerFailedException) {
            // Saved already (another tab or device) - its result keeps the puzzle it was saved for
            if ($handlerFailedException->getPrevious() instanceof StopwatchAlreadyFinished) {
                return new JsonResponse(['ok' => false], Response::HTTP_CONFLICT);
            }

            throw $handlerFailedException;
        }

        return new JsonResponse(['ok' => true]);
    }
}
