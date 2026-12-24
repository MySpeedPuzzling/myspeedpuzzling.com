<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastHostView;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The director page's read (venue-parts.md §3 "As built: B"): `GET …/broadcast/state?day={scope}` → BroadcastHostView.
 * Hosts only (StageHostApi), `no_day` 404 for an event without an online round. Read on `stage.signal` (the hosts'
 * topic) and every 5 s.
 */
final class OnlineBroadcastStateController extends AbstractController
{
    public function __construct(
        private readonly StageHostApi $api,
        private readonly StageDays $stageDays,
        private readonly BroadcastHostView $view,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/stav',
            'en' => '/en/online-competitions/{competitionId}/broadcast/state',
            'es' => '/es/online-competitions/{competitionId}/broadcast/state',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/state',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/state',
            'de' => '/de/online-competitions/{competitionId}/broadcast/state',
        ],
        name: 'online_broadcast_state',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $playerId = $this->api->authorise($request, $competitionId, write: false);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $scope = $request->query->getString('day');
        $day = $this->stageDays->pick($competitionId, $scope === '' ? null : $scope);

        if ($day === null) {
            return OfficialResultsApi::error('no_day', JsonResponse::HTTP_NOT_FOUND);
        }

        return OfficialResultsApi::json($this->view->of($day, $this->stageDays->allOf($competitionId), $playerId));
    }
}
