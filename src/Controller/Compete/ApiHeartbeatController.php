<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\LiveVideo\StudioInviteSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Value\OnlineHeartbeat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A participant's phone's heartbeat, every 3 s until the round starts, every 15 s then (docs/features/online-competitions/README.md §5.3, §5.6):
 * - the beat goes to the presence of their current round (OnlinePresence, redis-state) when they are entered in it -
 *   as the participant's presence only from the device holding the entry (or any while none holds it): another
 *   device's beat (a second phone, a laptop that never agreed to the photos) is kept apart, never over it;
 * - the answer `{serverNowMs, stateHash, settingsHash, roundId, takenOverBy, clock}` is a clock sample, the hint to fetch the
 *   state again (the round clock's hash, the hash of the round's online timing settings the phone uses or the round
 *   itself differ from what the phone holds - neither hash has the round id, so it is sent too; `settingsHash`:
 *   OnlineParticipantSettings, so an organiser's change reaches a phone even when the push after the save did not),
 *   the round's `clock` itself (the stopwatch push's fields: a phone whose live stream delivers nothing counts down
 *   from this answer, start-precision.md), and `takenOverBy` = the device holding the entry when it is another one (the last to send `device.ready`).
 *
 * A page that still shows another round than its link is about (its `roundId`) also gets `calledAtMs` - when the hosts last
 * called everybody to this one (NextRoundTaps::calledAt()), or null.
 *
 * While live video is available (LiveVideoSettings) the answer also carries `studioInviteId` - the participant's
 * invitation to the studio that waits for their answer, or null (contract phase-1b.md §4): the way the
 * invitation reaches the phone. It comes from redis-state (StudioInviteSignal), never from Postgres; without a media server the
 * answer stays exactly as it was before live video.
 *
 * Postgres is not asked on the way: the link comes from OnlineAccessLight's cache (one lookup a minute per link) and
 * both hashes from its per-round cache - pinned by the heartbeat's query budget test. A presence store that is down
 * never fails a heartbeat: the clock sample and the hint still go out.
 */
final class ApiHeartbeatController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly OnlinePresence $onlinePresence,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly StudioInviteSignal $studioInviteSignal,
        private readonly NextRoundTaps $nextRoundTaps,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/api/compete/{token}/heartbeat', name: 'compete_api_heartbeat', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admitHeartbeat($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $access = $this->onlineAccessLight->forToken($token);
        } catch (OnlineLinkNotFound) {
            return $this->api->error('unknown_link', JsonResponse::HTTP_NOT_FOUND);
        }

        $body = $this->api->body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $heartbeat = OnlineHeartbeat::read($body);

        if ($heartbeat === null) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($access->roundId !== null && $access->entryId !== null) {
            try {
                $holdsEntry = $access->activeDeviceId === null || $access->activeDeviceId === $heartbeat->deviceId;
                $this->onlinePresence->beat($access->roundId, $access->presenceKey(), $heartbeat->telemetry, $this->api->nowMs(), $holdsEntry);
            } catch (\Throwable $e) {
                $this->logger->warning('Recording an online heartbeat failed', [
                    'round_id' => $access->roundId,
                    'exception' => $e,
                ]);
            }
        }

        // The person is here, whatever round their page is about now - also one they are not entered in: what the lounge holds
        // for them stays (LiveVideoVoices::pagesAreGone()) - a camera only while the device that turned it on beats, and as
        // the connection that device reports here (LoungeCameraDevices::connectionsOf())
        try {
            $this->onlinePresence->seen($access->competitionId, $access->participantId, $heartbeat->deviceId, $this->api->nowMs(), $heartbeat->connection, $heartbeat->cameraOff);

            // Their page stays with a round that is over: the hosts of the next one see who still looks at a result
            if ($access->nextRoundId !== null && $access->roundId !== null) {
                $this->nextRoundTaps->stays($access->participantId, $access->nextRoundId, $access->roundId, $this->api->nowMs());
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Recording that somebody\'s page is open failed', [
                'competition_id' => $access->competitionId,
                'exception' => $e,
            ]);
        }

        $takenOverBy = $access->activeDeviceId !== null && $access->activeDeviceId !== $heartbeat->deviceId
            ? $access->activeDeviceId
            : null;

        $hashes = $access->roundId === null ? null : $this->onlineAccessLight->roundHashes($access->roundId);
        $answer = [
            'stateHash' => $hashes['stateHash'] ?? null,
            'settingsHash' => $hashes['settingsHash'] ?? null,
            'roundId' => $access->roundId,
            'takenOverBy' => $takenOverBy,
            'clock' => $hashes['clock'] ?? null,
        ];

        // The page is still with another round than its link: when the hosts called everybody to this one, it must not wait
        // for whatever its person is in the middle of (README §5.4 "After a round")
        $saysRound = $body['roundId'] ?? null;

        if ($access->roundId !== null && is_string($saysRound) && strtolower($saysRound) !== $access->roundId) {
            $answer['calledAtMs'] = $this->nextRoundTaps->calledAt($access->roundId);
        }

        if ($this->liveVideoSettings->isAvailable()) {
            $answer['studioInviteId'] = $access->roundId === null || $access->entryId === null
                ? null
                : $this->studioInviteSignal->open($access->roundId, $access->participantId);
        }

        return $this->api->json($answer);
    }
}
