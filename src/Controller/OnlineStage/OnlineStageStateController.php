<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use SpeedPuzzling\Web\Services\Stage\StageHostView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The stage page's read (venue-parts.md §3): `GET …/stage/state?day={scope}` → StageHostView's answer - the preview,
 * the number a click is made on, every slide (held back ones too). Hosts only (StageHostApi), `no_day` 404 for an event
 * without an online round. The page reads it on `stage.signal` (the hosts' topic) and every 5 s.
 */
final class OnlineStageStateController extends AbstractController
{
    public function __construct(
        private readonly StageHostApi $api,
        private readonly StageDays $stageDays,
        private readonly StageHostView $stageHostView,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena/stav',
            'en' => '/en/online-competitions/{competitionId}/stage/state',
            'es' => '/es/online-competitions/{competitionId}/stage/state',
            'ja' => '/ja/online-competitions/{competitionId}/stage/state',
            'fr' => '/fr/online-competitions/{competitionId}/stage/state',
            'de' => '/de/online-competitions/{competitionId}/stage/state',
        ],
        name: 'online_stage_state',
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

        return OfficialResultsApi::json($this->stageHostView->of($day, $this->stageDays->allOf($competitionId), $playerId));
    }
}
