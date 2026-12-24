<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Exceptions\StageWatchDayNotFound;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastWatchGate;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastWatchState;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\StageWatchApi;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What "Watch the broadcast" shows now (OnlineBroadcastWatchController): BroadcastWatchState - the stream's id, the
 * round's clock and the live results - plus `serverNowMs`. Read on the day's public signals (`online.board`, a clock push)
 * and every 15 s; per client IP on the people limit of the watch pages (a club behind one address). `not_found` 404 for
 * an unknown event, a draft (its editors excepted), and while the Broadcast is off or has no stream - the page closes then.
 */
final class OnlineBroadcastWatchStateController extends AbstractController
{
    public function __construct(
        private readonly BroadcastWatchGate $gate,
        private readonly BroadcastWatchState $broadcastWatchState,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'online_rate_limiter.online_watch_people_ip')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/sledovat/state',
            'en' => '/en/online-competitions/{competitionId}/broadcast/watch/state',
            'es' => '/es/online-competitions/{competitionId}/broadcast/watch/state',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/watch/state',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/watch/state',
            'de' => '/de/online-competitions/{competitionId}/broadcast/watch/state',
        ],
        name: 'online_broadcast_watch_state',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $limited = StageWatchApi::limit($request, $this->limiter);

        if ($limited !== null) {
            return $limited;
        }

        try {
            $watch = $this->gate->open($competitionId, $request->query->getString('day'));
        } catch (CompetitionNotFound | DraftNotVisible | StageWatchDayNotFound) {
            return OfficialResultsApi::error('not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        if ($watch->isOpen() === false) {
            return OfficialResultsApi::error('not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        return OfficialResultsApi::json($this->broadcastWatchState->of($watch, $this->retrieveLoggedUserProfile->getProfile()?->playerId) + [
            'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
        ]);
    }
}
