<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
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
 * "Back to 0:00": {"newStopwatchId": "…"}, made by the page as for Start. Puzzle, name and people go on with it
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ApiBackToZeroController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/api/stopwatch/{stopwatchId}/back-to-zero',
        name: 'api_stopwatch_back_to_zero',
        methods: ['POST'],
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, string $stopwatchId, Request $request): JsonResponse
    {
        /** @var mixed $data */
        $data = json_decode($request->getContent(), true);
        $newStopwatchId = is_array($data) ? ($data['newStopwatchId'] ?? null) : null;

        if (Uuid::isValid($stopwatchId) === false || is_string($newStopwatchId) === false || Uuid::isValid($newStopwatchId) === false) {
            return new JsonResponse(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->messageBus->dispatch(new SetStopwatchBackToZero(Uuid::fromString($stopwatchId), Uuid::fromString($newStopwatchId), $user->getUserIdentifier()));
        } catch (HandlerFailedException $exception) {
            // The others are in the middle of it: their clocks stay, and so does this one
            if ($exception->getPrevious() instanceof StopwatchAlreadyStarted) {
                return new JsonResponse(['ok' => false], Response::HTTP_CONFLICT);
            }

            throw $exception;
        }

        return new JsonResponse(['ok' => true]);
    }
}
