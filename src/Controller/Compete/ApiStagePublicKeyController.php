<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Exceptions\LiveVideoBanned;
use SpeedPuzzling\Web\Exceptions\NotStandingOnStage;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Services\Stage\StageAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A guest's key of the day's public stage meeting `stage:{event}:{day}` (venue-parts.md §3 "As built: S"):
 * `POST /api/compete/{token}/stage/public-key` - asked by the compete page only while the stage answer lists its person
 * as standing (assets/online/stage_public_room.js, role `guest`), so "Watch the stage" sees the guest too.
 * LiveVideoKeys::stageGuest(): their `p:` id of the day as in the hall, the `puzzler` role; a ban refuses it.
 *
 * Refusals (the link's usual ones first, OnlineParticipantApi): `video_unavailable` 409 without live video,
 * `spectators_off` 409 while "Allow spectators" is off, `not_standing` 409 unless the Stage lists them as standing now
 * (StageGuests through OnlineStageView - a Thank you, their Leave, starting to solve end it) or the stage is refused to
 * them (StageAccess), `video_banned` 403, `video_unreachable` 503. A guest who stops standing leaves the meeting by their
 * page and is deleted there by the server all the same (StageMeetingRemoval); the watch page draws only who the Stage
 * lists, whatever a page publishes.
 */
final class ApiStagePublicKeyController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly LoungeAccess $loungeAccess,
        private readonly StageAccess $stageAccess,
        private readonly OnlineStageView $onlineStageView,
        private readonly OnlineStageSettingsRepository $settingsRepository,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/api/compete/{token}/stage/public-key', name: 'compete_api_stage_public_key', methods: ['POST'])]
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

        if ($this->settingsRepository->switchesOf($access->competition->id->toString())->spectatorsAllowed === false) {
            return $this->api->error('spectators_off', JsonResponse::HTTP_CONFLICT);
        }

        $day = $this->loungeAccess->dayOf($access);
        $participantId = strtolower($access->participant->id->toString());

        if (
            $day === null
            || $access->round === null
            || $this->stageAccess->refusal($access, $day) !== null
            || !in_array($participantId, array_map(strtolower(...), $this->onlineStageView->of($day)['guests'] ?? []), true)
        ) {
            return $this->api->error('not_standing', JsonResponse::HTTP_CONFLICT);
        }

        try {
            $key = $this->liveVideoKeys->stageGuest($access);
        } catch (LiveVideoBanned) {
            return $this->api->error('video_banned', JsonResponse::HTTP_FORBIDDEN);
        } catch (NotStandingOnStage) {
            return $this->api->error('not_standing', JsonResponse::HTTP_CONFLICT);
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->log($e->isRoutine ? LogLevel::INFO : LogLevel::WARNING, 'A guest\'s public stage key could not be made', [
                'competition_id' => $access->competition->id->toString(),
                'exception' => $e,
            ]);

            return $this->api->error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->api->json($key->toArray());
    }
}
