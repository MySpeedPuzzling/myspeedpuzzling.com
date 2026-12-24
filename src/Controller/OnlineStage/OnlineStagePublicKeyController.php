<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A host's key of the day's public stage meeting `stage:{event}:{day}` (venue-parts.md §3 "As built: S"): what the hosts'
 * Stage page publishes into beside the hall, so "Watch the stage" sees them without ever being in the hall
 * (assets/online/stage_public_room.js, role `host`). `{"day": "<hall scope>"}` → LiveVideoKeys::stageHost() - their `h:`
 * id as in the hall, the `host` role.
 *
 * The event's hosts only (StageHostApi: COMPETITION_EDIT + ONLINE_ROUNDS_MANAGE, JSON, the CSRF header). Then
 * `unknown_day` 422, `spectators_off` 409 while "Allow spectators" is off or there is no live video (the page asks again
 * now and then: the switch may come on), `video_unreachable` 503. Locale-free like the compete API: the page's module
 * builds the address from the event's id.
 */
final class OnlineStagePublicKeyController extends AbstractController
{
    public function __construct(
        private readonly StageHostApi $api,
        private readonly StageDays $stageDays,
        private readonly OnlineStageSettingsRepository $settingsRepository,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/online-stage/{competitionId}/public-key',
        name: 'online_stage_public_key',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $playerId = $this->api->authorise($request, $competitionId, write: true);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $day = $this->stageDays->ofScope(strtolower($competitionId), is_string($body['day'] ?? null) ? $body['day'] : '');

        if ($day === null) {
            return OfficialResultsApi::error('unknown_day', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->liveVideoSettings->isAvailable() === false || $this->settingsRepository->switchesOf($competitionId)->spectatorsAllowed === false) {
            return OfficialResultsApi::error('spectators_off', JsonResponse::HTTP_CONFLICT);
        }

        try {
            $key = $this->liveVideoKeys->stageHost($playerId, $day->firstRound());
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->log($e->isRoutine ? LogLevel::INFO : LogLevel::WARNING, 'A host\'s public stage key could not be made', [
                'competition_id' => $competitionId,
                'exception' => $e,
            ]);

            return OfficialResultsApi::error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        return OfficialResultsApi::json($key->toArray());
    }
}
