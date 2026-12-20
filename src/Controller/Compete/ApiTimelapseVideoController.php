<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineTimelapseVideoNotFound;
use SpeedPuzzling\Web\Message\ShareOnlineTimelapseVideo;
use SpeedPuzzling\Web\Query\GetOnlineTimelapseVideos;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEarlierRounds;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseViewer;
use SpeedPuzzling\Web\Value\OnlineTimelapseVideoStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The person's time-lapse video on the compete page (venue.md §5 "Your time-lapse is ready", panel
 * `timelapse_video_panel.js`) - the personal link is the owner, so a guest watches and downloads here too.
 * GET → `{video: null}` or `{video: {status: rendering|ready|failed, watchUrl, downloadUrl, shared, pageUrl,
 * durationMs}}` (links presigned for this answer, `private, no-store`); POST `{shared: bool}` → the same. `timelapse_off`
 * 404 while the time-lapse is not offered. `?round=<id>`: of another round of the event the person was in ("Your earlier
 * rounds", earlier_rounds_panel.js) - their own entry there by the same rules, anything else is `{video: null}`.
 */
final class ApiTimelapseVideoController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly MessageBusInterface $messageBus,
        private readonly OnlineTimelapseSettings $onlineTimelapseSettings,
        private readonly GetOnlineTimelapseVideos $getOnlineTimelapseVideos,
        private readonly OnlineTimelapseViewer $onlineTimelapseViewer,
        private readonly OnlineEarlierRounds $onlineEarlierRounds,
    ) {
    }

    #[Route(path: '/api/compete/{token}/timelapse/video', name: 'compete_api_timelapse_video', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        if ($this->onlineTimelapseSettings->isOn() === false) {
            return $this->api->error('timelapse_off', JsonResponse::HTTP_NOT_FOUND);
        }

        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $roundId = $request->query->getString('round');
        $entryId = $roundId === '' || strtolower($roundId) === $access->round?->id->toString()
            ? $access->entry?->id->toString()
            : $this->onlineEarlierRounds->entryIdIn($access, $roundId);
        $video = $entryId === null ? null : $this->getOnlineTimelapseVideos->ofEntry($entryId);

        // The video of the person's own entry only (a team's is its captain's - their link)
        if ($video !== null && $video->participantId !== $access->participant->id->toString()) {
            $video = null;
        }

        if ($request->isMethod('POST')) {
            $body = $this->api->body($request);

            if ($body instanceof JsonResponse) {
                return $body;
            }

            if (!is_bool($body['shared'] ?? null)) {
                return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ($video === null || $video->isReady() === false) {
                return $this->api->error('timelapse_video_not_ready', JsonResponse::HTTP_CONFLICT);
            }

            try {
                $this->messageBus->dispatch(new ShareOnlineTimelapseVideo($video->videoId, $access->participant->id->toString(), $body['shared']));
            } catch (HandlerFailedException $e) {
                if ($e->getPrevious() instanceof OnlineTimelapseVideoNotFound) {
                    return $this->api->error('timelapse_video_not_ready', JsonResponse::HTTP_CONFLICT);
                }

                throw $e;
            }

            $video = $this->getOnlineTimelapseVideos->ofEntry((string) $entryId);
        }

        if ($video === null) {
            return $this->api->json(['video' => null]);
        }

        return $this->api->json(['video' => [
            'status' => $video->status->value,
            'watchUrl' => $video->status === OnlineTimelapseVideoStatus::Ready ? $this->onlineTimelapseViewer->watchUrl($video) : null,
            'downloadUrl' => $video->status === OnlineTimelapseVideoStatus::Ready ? $this->onlineTimelapseViewer->downloadUrl($video) : null,
            'shared' => $video->isShared(),
            'pageUrl' => $video->status === OnlineTimelapseVideoStatus::Ready ? $this->generateUrl('online_timelapse_watch', ['videoId' => $video->videoId]) : null,
            'durationMs' => $video->durationMs,
        ]]);
    }
}
