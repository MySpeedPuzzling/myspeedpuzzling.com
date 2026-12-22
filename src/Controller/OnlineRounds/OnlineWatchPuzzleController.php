<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundPuzzle;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundPuzzleWire;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineWatchGate;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The round's puzzle for the public watch page (join-link.md "As built: the puzzle card on the watch page"): the same
 * `puzzle` / `puzzleReveal` a puzzler's state carries (OnlineRoundPuzzleWire over OnlineRoundPuzzle - nothing of a
 * secret puzzle but its piece count, never the pieces question's total), plus the round's start (a reveal at that
 * moment reads "at GO") and the server's now (the moment of the next read). Read by assets/online/watch_puzzle.js at
 * load, on the data-free `online.puzzle` push of the stopwatch topic and at the moment the reveal comes.
 *
 * The same right as the page (OnlineWatchGate): anybody for a public event, its editors for a draft, 404 otherwise; per
 * client IP on a limit of its own (a club watching behind one address). Never cached: a reveal changes it by the clock.
 */
final class OnlineWatchPuzzleController extends AbstractController
{
    public function __construct(
        private readonly OnlineWatchGate $onlineWatchGate,
        private readonly OnlineRoundPuzzle $onlineRoundPuzzle,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'online_rate_limiter.online_watch_puzzle_ip')]
        private readonly RateLimiterFactoryInterface $onlineWatchPuzzleIpLimiter,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/sledovat/puzzle',
            'en' => '/en/online-rounds/{roundId}/watch/puzzle',
            'es' => '/es/online-rounds/{roundId}/watch/puzzle',
            'ja' => '/ja/online-rounds/{roundId}/watch/puzzle',
            'fr' => '/fr/online-rounds/{roundId}/watch/puzzle',
            'de' => '/de/online-rounds/{roundId}/watch/puzzle',
        ],
        name: 'online_watch_puzzle',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        $limit = $this->onlineWatchPuzzleIpLimiter->create($request->getClientIp() ?? 'unknown')->consume();

        if ($limit->isAccepted() === false) {
            $refusal = OfficialResultsApi::error('rate_limited', JsonResponse::HTTP_TOO_MANY_REQUESTS);
            // @phpstan-ignore clock.systemTime (rate-limiter retry-after: the limiter counts on the system clock)
            $refusal->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $refusal;
        }

        try {
            $watch = $this->onlineWatchGate->open($roundId);
        } catch (CompetitionRoundNotFound | DraftNotVisible) {
            return OfficialResultsApi::error('not_found', JsonResponse::HTTP_NOT_FOUND);
        } catch (OnlineRoundNotFound) {
            return OfficialResultsApi::error('round_not_online', JsonResponse::HTTP_NOT_FOUND);
        }

        $round = $watch->round;
        $now = $this->clock->now();
        $clock = RoundClock::fromRound($round, $now);
        $puzzle = $this->onlineRoundPuzzle->forRound($round->id->toString(), $now);

        $response = OfficialResultsApi::json([
            'round' => [
                'puzzle' => OnlineRoundPuzzleWire::puzzle($puzzle),
                'puzzleReveal' => OnlineRoundPuzzleWire::reveal($round, $puzzle, $clock->startedAtMs),
                'startedAtMs' => $clock->startedAtMs,
            ],
            'serverNowMs' => RoundClock::milliseconds($now),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
