<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A spectator's key to a round's studio - **retired** (design §5.2, venue-parts.md §3 "As built: S"): the studio meeting
 * gets no spectators any more, "Watch the stage" (`online_stage_watch`, OnlineStageWatchTokenController) replaced the
 * page this served, and that page now redirects there (OnlineWatchController). A watch page of before still open asks
 * here after a lost connection: `watch_moved` 404, which it reads as "the studio is gone" and stops asking
 * (watch_view.js tokenRefusal()). The client IP's limit stays first (`rate_limited` 429). Deleted by the cleanup after
 * the February events (docs/TODO.md).
 */
final class OnlineWatchTokenController extends AbstractController
{
    // The spectators of one meeting (ONLINE_WATCH_MAX_SPECTATORS not set) - "Watch the stage" uses the same number
    public const int DEFAULT_MAX_SPECTATORS = 200;

    public function __construct(
        #[Autowire(service: 'online_rate_limiter.online_watch_ip')]
        private readonly RateLimiterFactoryInterface $onlineWatchIpLimiter,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/sledovat/token',
            'en' => '/en/online-rounds/{roundId}/watch/token',
            'es' => '/es/online-rounds/{roundId}/watch/token',
            'ja' => '/ja/online-rounds/{roundId}/watch/token',
            'fr' => '/fr/online-rounds/{roundId}/watch/token',
            'de' => '/de/online-rounds/{roundId}/watch/token',
        ],
        name: 'online_watch_token',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        $limit = $this->onlineWatchIpLimiter->create($request->getClientIp() ?? 'unknown')->consume();

        if ($limit->isAccepted() === false) {
            // The limiter counts on the system clock
            $response = OfficialResultsApi::error('rate_limited', JsonResponse::HTTP_TOO_MANY_REQUESTS);
            // @phpstan-ignore clock.systemTime (rate-limiter retry-after: the limiter counts on the system clock)
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }

        return OfficialResultsApi::error('watch_moved', JsonResponse::HTTP_NOT_FOUND);
    }
}
