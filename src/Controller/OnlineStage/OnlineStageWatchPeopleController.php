<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\StageWatchApi;
use SpeedPuzzling\Web\Services\OnlineRounds\StageWatchState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Who is on "Watch the stage" now, by video id: OnlinePeople::forStageWatch() for this viewer - the hosts and the guests
 * standing, nobody else; a private player by the organiser's name, a guest blocked either way missing, a host the viewer
 * blocked missing. The page itself takes the same answer inside `…/state` (one read); this one is for a page that only
 * names (the walk, a later overlay). Refusals as StageWatchApi says.
 */
final class OnlineStageWatchPeopleController extends AbstractController
{
    public function __construct(
        private readonly StageWatchApi $api,
        private readonly StageWatchState $stageWatchState,
        #[Autowire(service: 'online_rate_limiter.online_watch_people_ip')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena/sledovat/people',
            'en' => '/en/online-competitions/{competitionId}/stage/watch/people',
            'es' => '/es/online-competitions/{competitionId}/stage/watch/people',
            'ja' => '/ja/online-competitions/{competitionId}/stage/watch/people',
            'fr' => '/fr/online-competitions/{competitionId}/stage/watch/people',
            'de' => '/de/online-competitions/{competitionId}/stage/watch/people',
        ],
        name: 'online_stage_watch_people',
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

        return OfficialResultsApi::json($this->stageWatchState->of($watch, $this->api->viewerPlayerId())['people']);
    }
}
