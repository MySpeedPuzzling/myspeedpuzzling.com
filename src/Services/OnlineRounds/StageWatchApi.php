<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Exceptions\StageWatchDayNotFound;
use SpeedPuzzling\Web\Results\OnlineStageWatchDay;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The common part of "Watch the stage"'s JSON endpoints (OnlineStageWatchStateController, …PeopleController,
 * …TokenController): the client IP's limit first, then the gate - every refusal the same JSON, `private, no-store`:
 * - `rate_limited` 429 + Retry-After;
 * - `not_found` 404: an unknown event, a draft (its editors excepted), an event without an online round - and **"Allow
 *   spectators" off**, or no live video that day: no public page at all, so the same answer as an event that does not
 *   exist (`spectators_off` is no word a stranger needs).
 */
final readonly class StageWatchApi
{
    public function __construct(
        private OnlineStageWatchGate $gate,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    public static function limit(Request $request, RateLimiterFactoryInterface $limiter): null|JsonResponse
    {
        $limit = $limiter->create($request->getClientIp() ?? 'unknown')->consume();

        if ($limit->isAccepted()) {
            return null;
        }

        $refusal = OfficialResultsApi::error('rate_limited', JsonResponse::HTTP_TOO_MANY_REQUESTS);
        // @phpstan-ignore clock.systemTime (rate-limiter retry-after: the limiter counts on the system clock)
        $refusal->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

        return $refusal;
    }

    /**
     * The day to answer about, or the refusal to give
     */
    public function open(string $competitionId, Request $request): OnlineStageWatchDay|JsonResponse
    {
        try {
            $watch = $this->gate->open($competitionId, $request->query->getString('day'));
        } catch (CompetitionNotFound | DraftNotVisible | StageWatchDayNotFound) {
            return OfficialResultsApi::error('not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        return $watch->isOpen() ? $watch : OfficialResultsApi::error('not_found', JsonResponse::HTTP_NOT_FOUND);
    }

    /**
     * The signed-in viewer's player - null for a visitor (blocks apply only where somebody is signed in)
     */
    public function viewerPlayerId(): null|string
    {
        return $this->retrieveLoggedUserProfile->getProfile()?->playerId;
    }
}
