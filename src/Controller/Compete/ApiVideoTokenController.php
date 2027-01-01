<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Exceptions\LiveVideoBanned;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\RecordStudioGuestPresence;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\LiveVideo\LostStudioGuests;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Value\LiveVideoDeviceRole;
use SpeedPuzzling\Web\Value\LiveVideoRoomKind;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineHeartbeat;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A participant's access token to a video room of their current round (docs/features/online-competitions/contracts/
 * phase-1b.md §3, §5): `{deviceId, room: "hall" | "studio", role: "camera" | "screen"}` (role defaults to camera) →
 * `{serverNowMs, provider, …}` (LiveVideoKeys::participant(): `token, identity, room, voices` - venue.md
 * §2.4). The personal link is the access right
 * (OnlineParticipantApi: rate limits, unknown links, JSON errors), then:
 * - live video must be available - `video_unavailable` 409 (LiveVideoSettings). The hall is every online round's
 *   (OnlineRound::hostsCanBeHeard()): with puzzle cameras, with a simple timer's talking camera, or - the camera only for
 *   the photos, Live video off - with a key that listens and sends nothing (puzzlersOnlyListen()); the studio only with
 *   `videoEnabled`;
 * - the link's current round (`round_not_online` 409), the participant entered in it (`not_entered` 409);
 * - the camera role only for the device holding the entry (the last `device.ready`, OnlineEntry::$activeDeviceId) -
 *   any other device asks as a screen (`not_active_device` 409);
 * - the studio only with a joined invitation (`studio_not_joined` 409) of a guest who was there all the time since -
 *   somebody gone for too long needs a new one (`studio_connection_lost` 409, LostStudioGuests);
 * - `invalid_fields` 422 for a body that names no device, room or role;
 * - `video_banned` 403 for a participant a host kept out of the event's video (LiveVideoBan);
 * - `video_unreachable` 503 when RealtimeKit did not answer (logged as a warning), or another request makes the same
 *   room right now, or a call failed a moment ago (info) - the page asks again by itself.
 *
 * Nothing tells us who is in the studio: the key of a guest with a joined invitation records them on air
 * (RecordStudioGuestPresence) - they ask for it right before joining; the host's "Thank you" deletes their participant
 * in the studio (StudioLiveUpdates::ended()), which ends their connection and every key of theirs there. Thanked while the
 * key was being made: the invitation is looked at once more, the participant deleted and the key never handed out
 * (`studio_not_joined`).
 */
final class ApiVideoTokenController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly OnlineEntryRepository $onlineEntryRepository,
        private readonly StudioInviteRepository $studioInviteRepository,
        private readonly ClockInterface $clock,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly OnlinePresence $onlinePresence,
        private readonly LostStudioGuests $lostStudioGuests,
    ) {
    }

    #[Route(path: '/api/compete/{token}/video-token', name: 'compete_api_video_token', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        // No live video on this server: answered without the database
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
        $room = is_string($body['room'] ?? null) ? LiveVideoRoomKind::askable($body['room']) : null;
        $role = $body['role'] ?? LiveVideoDeviceRole::Camera->value;
        $role = is_string($role) ? LiveVideoDeviceRole::tryFrom($role) : null;

        if ($deviceId === null || $room === null || $role === null) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $round = $access->round;

        if ($round === null || $access->onlineRound === null) {
            return $this->api->error('round_not_online', JsonResponse::HTTP_CONFLICT);
        }

        // The hall wherever the hosts can go live; the old studio only where puzzle cameras stream
        if ($room === LiveVideoRoomKind::Studio ? $access->onlineRound->videoEnabled === false : $access->onlineRound->hostsCanBeHeard() === false) {
            return $this->api->error('video_unavailable', JsonResponse::HTTP_CONFLICT);
        }

        if ($access->entry === null) {
            return $this->api->error('not_entered', JsonResponse::HTTP_CONFLICT);
        }

        if ($role === LiveVideoDeviceRole::Camera && $this->onlineEntryRepository->ofEntry($access->entry->id->toString())?->activeDeviceId !== $deviceId) {
            return $this->api->error('not_active_device', JsonResponse::HTTP_CONFLICT);
        }

        // Here from now on, before its camera can be in the hall - not only from its first heartbeat (LoungeCameraDevices)
        if ($role === LiveVideoDeviceRole::Camera && $room === LiveVideoRoomKind::Hall && $access->onlineRound->puzzlersOnlyListen() === false) {
            try {
                $this->onlinePresence->seen($access->competition->id->toString(), $access->participant->id->toString(), $deviceId, $this->api->nowMs());
            } catch (\Throwable $e) {
                $this->logger->warning('Recording that a camera\'s page is open failed', ['exception' => $e]);
            }
        }

        if ($room === LiveVideoRoomKind::Studio) {
            $invite = $this->studioInviteRepository->latestOf($round->id->toString(), $access->participant->id->toString());

            if ($invite?->statusAt($this->clock->now()) !== StudioInviteStatus::Joined) {
                return $this->api->error('studio_not_joined', JsonResponse::HTTP_CONFLICT);
            }

            // Gone for too long and back: nobody is put on air again without a new invitation, also when no host looked
            if ($this->lostStudioGuests->endIfLost($invite)) {
                return $this->api->error('studio_connection_lost', JsonResponse::HTTP_CONFLICT);
            }
        }

        try {
            $key = $this->liveVideoKeys->participant($access, $room);
        } catch (LiveVideoBanned) {
            return $this->api->error('video_banned', JsonResponse::HTTP_FORBIDDEN);
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->log($e->isRoutine ? LogLevel::INFO : LogLevel::WARNING, 'A participant\'s video key could not be made', [
                'round_id' => $round->id->toString(),
                'exception' => $e,
            ]);

            return $this->api->error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        if (
            $room === LiveVideoRoomKind::Studio
            && $this->isStillGuest($round->id->toString(), $access->participant->id->toString(), $role) === false
        ) {
            $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $access->competition->id->toString(),
                participantIds: [$access->participant->id->toString()],
                scope: LiveVideoScope::studio($round->id->toString())->value,
            ));

            return $this->api->error('studio_not_joined', JsonResponse::HTTP_CONFLICT);
        }

        return $this->api->json($key->toArray());
    }

    /**
     * The invitation still stands now that the key is made - the camera's key also puts the guest on air
     */
    private function isStillGuest(string $roundId, string $participantId, LiveVideoDeviceRole $role): bool
    {
        if ($role !== LiveVideoDeviceRole::Camera) {
            return $this->studioInviteRepository->isJoinedNow($roundId, $participantId);
        }

        return $this->messageBus->dispatch(new RecordStudioGuestPresence(
            roundId: $roundId,
            participantId: $participantId,
            at: $this->clock->now(),
        ))->last(HandledStamp::class)?->getResult() === true;
    }
}
