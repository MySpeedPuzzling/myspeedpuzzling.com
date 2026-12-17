<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineWatchGate;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Who is on air in the round's studio, for the public watch page (docs/features/online-competitions/venue-parts.md §0, §1):
 * OnlinePeople::forPublic() - what a signed-out visitor may see, whoever asks, of the studio's guests and hosts only.
 *
 * The same right as the page's video key (OnlineWatchTokenController): anybody for a public event, its editors for a
 * draft, 404 otherwise; per client IP as many reads as keys, counted on their own.
 */
final class OnlineWatchPeopleController extends AbstractController
{
    public function __construct(
        private readonly OnlineWatchGate $onlineWatchGate,
        private readonly OnlinePeople $onlinePeople,
        #[Autowire(service: 'online_rate_limiter.online_watch_ip')]
        private readonly RateLimiterFactoryInterface $onlineWatchIpLimiter,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/sledovat/people',
            'en' => '/en/online-rounds/{roundId}/watch/people',
            'es' => '/es/online-rounds/{roundId}/watch/people',
            'ja' => '/ja/online-rounds/{roundId}/watch/people',
            'fr' => '/fr/online-rounds/{roundId}/watch/people',
            'de' => '/de/online-rounds/{roundId}/watch/people',
        ],
        name: 'online_watch_people',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        if ($this->onlineWatchIpLimiter->create('people-' . ($request->getClientIp() ?? 'unknown'))->consume()->isAccepted() === false) {
            return OfficialResultsApi::error('rate_limited', JsonResponse::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $watch = $this->onlineWatchGate->open($roundId);
        } catch (CompetitionRoundNotFound | DraftNotVisible) {
            return OfficialResultsApi::error('not_found', JsonResponse::HTTP_NOT_FOUND);
        } catch (OnlineRoundNotFound) {
            return OfficialResultsApi::error('round_not_online', JsonResponse::HTTP_NOT_FOUND);
        }

        return OfficialResultsApi::json($this->onlinePeople->forPublic($watch->round));
    }
}
