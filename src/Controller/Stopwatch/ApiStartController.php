<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ApiStartController extends AbstractController
{
    // An outbox older than a day is not trusted to know when Start was tapped
    private const int MAX_TAPPED_MILLISECONDS_AGO = 86_400_000;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/api/stopwatch/start',
        name: 'api_stopwatch_start',
        methods: ['POST'],
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, Request $request): JsonResponse
    {
        /** @var mixed $data */
        $data = json_decode($request->getContent(), true);
        $data = is_array($data) ? $data : [];
        $puzzleId = is_string($data['puzzleId'] ?? null) ? $data['puzzleId'] : null;

        // The stopwatch page makes the id when Start is tapped (the time counts at once, offline too - stopwatch_sync.js);
        // an older page lets the server make it
        $givenId = $data['stopwatchId'] ?? null;

        if ($givenId !== null && (is_string($givenId) === false || Uuid::isValid($givenId) === false)) {
            return new JsonResponse(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        $stopwatchId = $givenId !== null ? Uuid::fromString($givenId) : Uuid::uuid7();
        $tappedMillisecondsAgo = is_int($data['tappedMsAgo'] ?? null)
            ? max(0, min($data['tappedMsAgo'], self::MAX_TAPPED_MILLISECONDS_AGO))
            : 0;

        try {
            $this->messageBus->dispatch(
                new StartStopwatch(
                    $stopwatchId,
                    $user->getUserIdentifier(),
                    $puzzleId,
                    $tappedMillisecondsAgo,
                ),
            );
        } catch (HandlerFailedException $handlerFailedException) {
            // The id is somebody else's stopwatch - never this player's to start
            if ($handlerFailedException->getPrevious() instanceof StopwatchAlreadyStarted) {
                return new JsonResponse(['ok' => false], Response::HTTP_CONFLICT);
            }

            throw $handlerFailedException;
        }

        return new JsonResponse([
            'stopwatchId' => $stopwatchId->toString(),
            'status' => 'running',
            'serverTime' => $this->clock->now()->format('c'),
        ]);
    }
}
