<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * How many are still going in an online round's extra time after the limit (docs/features/online-competitions/
 * extra-time.md) - the stopwatch pages' "Extra time 1:48 · 3 still going" (round_stopwatch_controller.js asks while the
 * extra time runs). The live board's own count (OnlineBoard `counts.stillGoing`: an entry that made contact with neither a
 * finish, nor pieces, nor an "I have not finished" that stands) - the same rule the control room and the live results
 * read, never a second one. A number only, no names; null while no extra time runs (or no online timing). Public like the
 * stopwatch screen and its state; the board comes from OnlineBoard's cache (2 s). Never cached.
 */
final class RoundStopwatchStillGoingController extends AbstractController
{
    public function __construct(
        private readonly OnlineBoard $onlineBoard,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/round-stopwatch-still-going/{roundId}',
        name: 'round_stopwatch_still_going',
        requirements: ['roundId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'],
        methods: ['GET'],
    )]
    public function __invoke(string $roundId): JsonResponse
    {
        $board = $this->onlineBoard->of($roundId);

        $response = new JsonResponse([
            'stillGoing' => $board['counts']['stillGoing'] ?? null,
            'asOfMs' => $board['asOfMs'] ?? RoundClock::milliseconds($this->clock->now()),
        ]);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
