<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchCouldNotBePaused;
use SpeedPuzzling\Web\Message\StopStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatch;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ApiPauseController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly GetStopwatch $getStopwatch,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/api/stopwatch/{stopwatchId}/pause',
        name: 'api_stopwatch_pause',
        methods: ['POST'],
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, string $stopwatchId, Request $request): JsonResponse
    {
        /** @var mixed $data */
        $data = json_decode($request->getContent(), true);
        $shownTotalMilliseconds = is_array($data) && is_int($data['shownTotalMs'] ?? null) && $data['shownTotalMs'] >= 0
            ? $data['shownTotalMs']
            : null;
        $lap = is_array($data) && is_int($data['lap'] ?? null) && $data['lap'] >= 1 ? $data['lap'] : null;

        try {
            $this->messageBus->dispatch(
                new StopStopwatch(
                    Uuid::fromString($stopwatchId),
                    $user->getUserIdentifier(),
                    $shownTotalMilliseconds,
                    $lap,
                ),
            );
        } catch (HandlerFailedException $handlerFailedException) {
            if (!$handlerFailedException->getPrevious() instanceof StopwatchCouldNotBePaused) {
                throw $handlerFailedException;
            }
        }

        $stopwatch = $this->getStopwatch->byId($stopwatchId);

        return new JsonResponse([
            'ok' => true,
            'totalSeconds' => $stopwatch->totalSeconds,
            'serverTime' => $this->clock->now()->format('c'),
        ]);
    }
}
