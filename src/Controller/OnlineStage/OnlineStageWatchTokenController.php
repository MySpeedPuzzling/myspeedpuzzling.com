<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Controller\OnlineRounds\OnlineWatchTokenController;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\StudioSpectators;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\StageWatchApi;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A spectator's key of "Watch the stage" (design §6.1 option 2, venue-parts.md §3 "As built: S"): a hidden `viewer` of the
 * day's **public stage meeting** `stage:{event}:{day}` (LiveVideoKeys::stageWatcher(), `s:{random}`, hearing everybody
 * there) - never the hall: only the hosts on the Stage and the guests standing publish into that meeting, so the key can
 * reach no puzzle camera and no Lounge microphone.
 *
 * Anybody may ask: no session state, no CSRF token, no body. In this order:
 * - the client IP's limit (`online_watch_ip`, the old watch page's): `rate_limited` 429 + Retry-After;
 * - the gate (StageWatchApi): `not_found` 404 for an unknown event, a draft (its editors excepted), "Allow spectators" off
 *   or no live video that day;
 * - `stage_full` 409 once the meeting holds ONLINE_WATCH_MAX_SPECTATORS people (default 200) - RealtimeKit's own count,
 *   asked at most every few seconds (StudioSpectators::admitToStage());
 * - `video_unreachable` 503 when RealtimeKit did not answer.
 */
final class OnlineStageWatchTokenController extends AbstractController
{
    private readonly int $maxSpectators;

    public function __construct(
        private readonly StageWatchApi $api,
        private readonly StudioSpectators $spectators,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'online_rate_limiter.online_watch_ip')]
        private readonly RateLimiterFactoryInterface $limiter,
        // Not set = OnlineWatchTokenController::DEFAULT_MAX_SPECTATORS
        #[Autowire(env: 'default::ONLINE_WATCH_MAX_SPECTATORS')]
        null|string $maxSpectators = null,
    ) {
        $configured = trim($maxSpectators ?? '');
        $this->maxSpectators = $configured === '' || ctype_digit($configured) === false
            ? OnlineWatchTokenController::DEFAULT_MAX_SPECTATORS
            : max(1, (int) $configured);
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena/sledovat/token',
            'en' => '/en/online-competitions/{competitionId}/stage/watch/token',
            'es' => '/es/online-competitions/{competitionId}/stage/watch/token',
            'ja' => '/ja/online-competitions/{competitionId}/stage/watch/token',
            'fr' => '/fr/online-competitions/{competitionId}/stage/watch/token',
            'de' => '/de/online-competitions/{competitionId}/stage/watch/token',
        ],
        name: 'online_stage_watch_token',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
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

        $round = $watch->day->firstRound();

        if ($this->spectators->admitToStage(LiveVideoScope::stage($round), $this->maxSpectators) === false) {
            return OfficialResultsApi::error('stage_full', JsonResponse::HTTP_CONFLICT);
        }

        try {
            $key = $this->liveVideoKeys->stageWatcher($round);
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->log($e->isRoutine ? LogLevel::INFO : LogLevel::WARNING, 'A spectator\'s stage video key could not be made', [
                'competition_id' => $watch->competition->id->toString(),
                'exception' => $e,
            ]);

            return OfficialResultsApi::error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        return OfficialResultsApi::json($key->toArray());
    }
}
