<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineOrganiserApi;
use SpeedPuzzling\Web\Value\LiveVideoRoomKind;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeRemoval;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A moderator's or host's access token to a video room of an online round (docs/features/online-competitions/contracts/
 * phase-1b.md §3, §5 `online_video_token`): `{"room": "hall" | "studio"}` → `{provider, …}` (LiveVideoKeys::moderator():
 * the `host` role as `h:{random}` - venue.md §2.3). The control room adds `"call": true` for the hall: push-to-talk, an id
 * of its own (LiveVideoIdentity::call()). `video_unreachable` 503 when RealtimeKit did not answer.
 * JSON on the official results API's rules for the round's control room (OnlineOrganiserApi: ONLINE_ROUNDS_MANAGE,
 * `Content-Type: application/json`, the stateless CSRF header); `video_unavailable` 409 without live video (LiveVideoSettings)
 * and for the studio of a round whose live video is off, `invalid_fields` 422 for another room.
 * `{"room": "table", "tableId"}` (F3): a lounge table of the round's day, only while the host visits it (`not_at_table` 409).
 */
final class OnlineVideoTokenController extends AbstractController
{
    public function __construct(
        private readonly OnlineOrganiserApi $api,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LoungeDays $loungeDays,
        private readonly LoungeTables $loungeTables,
        private readonly LoungeRemoval $loungeRemoval,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/video-token',
            'en' => '/en/online-rounds/{roundId}/video-token',
            'es' => '/es/online-rounds/{roundId}/video-token',
            'ja' => '/ja/online-rounds/{roundId}/video-token',
            'fr' => '/fr/online-rounds/{roundId}/video-token',
            'de' => '/de/online-rounds/{roundId}/video-token',
        ],
        name: 'online_video_token',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        $access = $this->api->authorise($request, $roundId, review: false, write: true);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        // Every online round, whatever its cameras do: the hosts' Stage is theirs (venue-parts.md §3 "As built: hosts are
        // heard in every round")
        if ($this->liveVideoSettings->isAvailable() === false || $access['onlineRound']->hostsCanBeHeard() === false) {
            return OfficialResultsApi::error('video_unavailable', JsonResponse::HTTP_CONFLICT);
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        // The old studio only where puzzle cameras stream
        if (($body['room'] ?? null) === LiveVideoRoomKind::Studio->value && $access['onlineRound']->videoEnabled === false) {
            return OfficialResultsApi::error('video_unavailable', JsonResponse::HTTP_CONFLICT);
        }

        // A lounge table (F3): only while this host visits it - the visit is written first (OnlineModerationActController),
        // so the table's pages already say "A moderator is here" before anybody hears them
        if (($body['room'] ?? null) === LiveVideoScope::TABLE) {
            return $this->tableKey($access['playerId'], $access['round'], is_string($body['tableId'] ?? null) ? $body['tableId'] : '');
        }

        $room = is_string($body['room'] ?? null) ? LiveVideoRoomKind::askable($body['room']) : null;

        if ($room === null) {
            return OfficialResultsApi::error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $key = $this->liveVideoKeys->moderator($access['playerId'], $access['round'], $room, calls: ($body['call'] ?? null) === true);
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->log($e->isRoutine ? LogLevel::INFO : LogLevel::WARNING, 'A moderator\'s video key could not be made', [
                'round_id' => $access['round']->id->toString(),
                'exception' => $e,
            ]);

            return OfficialResultsApi::error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        return OfficialResultsApi::json($key->toArray());
    }

    private function tableKey(string $playerId, CompetitionRound $round, string $tableId): JsonResponse
    {
        $day = $this->loungeDays->ofRound($round);

        if ($day === null || !$this->loungeTables->isVisitedBy($day, $tableId, $playerId)) {
            return OfficialResultsApi::error('not_at_table', JsonResponse::HTTP_CONFLICT);
        }

        try {
            $key = $this->liveVideoKeys->moderatorAtTable($playerId, $round, $tableId);
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->log($e->isRoutine ? LogLevel::INFO : LogLevel::WARNING, 'A moderator\'s table video key could not be made', [
                'round_id' => $round->id->toString(),
                'exception' => $e,
            ]);

            return OfficialResultsApi::error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        // Asked again now that the key is made: a Leave of the same moment takes them out of the room and hands out nothing
        // (no host listens at a table that no longer says "A moderator is here")
        if (!$this->loungeTables->isVisitedBy($day, $tableId, $playerId)) {
            $identity = $this->liveVideoKeys->hostIdentityOf($round->competition->id->toString(), $playerId);

            if ($identity !== null) {
                $this->loungeRemoval->fromTables($round->competition->id->toString(), [], [], [strtolower($tableId) => [$identity]]);
            }

            return OfficialResultsApi::error('not_at_table', JsonResponse::HTTP_CONFLICT);
        }

        return OfficialResultsApi::json($key->toArray());
    }
}
