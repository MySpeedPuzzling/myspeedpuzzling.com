<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\StageWatchApi;
use SpeedPuzzling\Web\Services\OnlineRounds\StageWatchState;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What "Watch the stage" shows now (OnlineStageWatchController): StageWatchState - the Stage's public answer filtered
 * for this viewer, who is on it (names by video id), the round's clock and the live results, plus `serverNowMs`. Read on
 * the day's public signals (`online.stage`, `online.board`, a clock push) and every POLL_SECONDS; refusals as
 * StageWatchApi says (404 also while "Allow spectators" is off - the page closes then). Per client IP on the people
 * limit of the old watch page: a club watching behind one address.
 */
final class OnlineStageWatchStateController extends AbstractController
{
    public function __construct(
        private readonly StageWatchApi $api,
        private readonly StageWatchState $stageWatchState,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'online_rate_limiter.online_watch_people_ip')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena/sledovat/state',
            'en' => '/en/online-competitions/{competitionId}/stage/watch/state',
            'es' => '/es/online-competitions/{competitionId}/stage/watch/state',
            'ja' => '/ja/online-competitions/{competitionId}/stage/watch/state',
            'fr' => '/fr/online-competitions/{competitionId}/stage/watch/state',
            'de' => '/de/online-competitions/{competitionId}/stage/watch/state',
        ],
        name: 'online_stage_watch_state',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $limited = StageWatchApi::limit($request, $this->limiter);

        if ($limited !== null) {
            return $limited;
        }

        $watch = $this->api->open($competitionId, $request);

        if ($watch instanceof JsonResponse) {
            return $watch;
        }

        return OfficialResultsApi::json($this->stageWatchState->of($watch, $this->api->viewerPlayerId()) + [
            'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
        ]);
    }
}
