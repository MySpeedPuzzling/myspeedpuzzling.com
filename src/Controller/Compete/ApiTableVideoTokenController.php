<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Exceptions\LiveVideoBanned;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeRemoval;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Value\LiveVideoDeviceRole;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\OnlineHeartbeat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A participant's key of a lounge table's video room (venue-parts.md §4 "Tables", "As built: F3") -
 * `POST /api/compete/{token}/lounge/table/video-token` `{deviceId, tableId, role: "camera" | "screen"}` → the key answer of
 * ApiVideoTokenController (`{serverNowMs, provider, token, identity, room: "table:{id}", voices: ["*"]}`). Only for whom the
 * read rule seats there now (LoungeTables::sitsAt(), read fresh): `not_at_table` 409 - a knock, somebody solving, taken
 * out, a table closed. Asked once more after the key was made (a host's take out, a start, a leave of the same moment):
 * then they are taken out of that room again and the key is never handed out. The hall's conditions otherwise: video on
 * for the link's round, an entry there (`video_unavailable`, `not_entered` 409 - a table without video is a chat), the
 * camera role for the entry's device only (`not_active_device`), a ban (`video_banned` 403), RealtimeKit away
 * (`video_unreachable` 503).
 */
final class ApiTableVideoTokenController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LoungeAccess $loungeAccess,
        private readonly LoungeTables $loungeTables,
        private readonly LoungeRemoval $loungeRemoval,
        private readonly OnlineEntryRepository $onlineEntryRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/api/compete/{token}/lounge/table/video-token', name: 'compete_api_table_video_token', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        if ($this->liveVideoSettings->isAvailable() === false) {
            return $this->api->error('video_unavailable', JsonResponse::HTTP_CONFLICT);
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $body = $this->api->body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $deviceId = OnlineHeartbeat::deviceId($body['deviceId'] ?? null);
        $tableId = is_string($body['tableId'] ?? null) ? strtolower($body['tableId']) : null;
        $role = $body['role'] ?? LiveVideoDeviceRole::Camera->value;
        $role = is_string($role) ? LiveVideoDeviceRole::tryFrom($role) : null;

        if ($deviceId === null || $tableId === null || $role === null) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$this->liveVideoKeys->mayBeInTheHall($access)) {
            return $this->api->error($access->entry === null ? 'not_entered' : 'video_unavailable', JsonResponse::HTTP_CONFLICT);
        }

        assert($access->entry !== null);

        if ($role === LiveVideoDeviceRole::Camera && $this->onlineEntryRepository->ofEntry($access->entry->id->toString())?->activeDeviceId !== $deviceId) {
            return $this->api->error('not_active_device', JsonResponse::HTTP_CONFLICT);
        }

        $day = $this->loungeAccess->dayOf($access);
        $participantId = $access->participant->id->toString();

        if ($day === null || !$this->seated($access, $day, $tableId)) {
            return $this->api->error('not_at_table', JsonResponse::HTTP_CONFLICT);
        }

        try {
            $key = $this->liveVideoKeys->atTable($access, $tableId);
        } catch (LiveVideoBanned) {
            return $this->api->error('video_banned', JsonResponse::HTTP_FORBIDDEN);
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->log($e->isRoutine ? LogLevel::INFO : LogLevel::WARNING, 'A participant\'s table video key could not be made', [
                'table_id' => $tableId,
                'exception' => $e,
            ]);

            return $this->api->error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        // Asked again now that the key is made: whatever took them away meanwhile also takes them out of the room
        if (!$this->seated($access, $day, $tableId)) {
            $this->loungeRemoval->fromTables($access->competition->id->toString(), [$tableId => [$participantId]]);

            return $this->api->error('not_at_table', JsonResponse::HTTP_CONFLICT);
        }

        return $this->api->json($key->toArray());
    }

    /**
     * @phpstan-impure asked twice on purpose: the seat may be gone while the key is made
     */
    private function seated(OnlineAccessContext $access, LoungeDay $day, string $tableId): bool
    {
        return $this->loungeAccess->refusal($access, $day, fresh: true) === null
            && $this->loungeTables->sitsAt($day, $tableId, $access->participant->id->toString());
    }
}
