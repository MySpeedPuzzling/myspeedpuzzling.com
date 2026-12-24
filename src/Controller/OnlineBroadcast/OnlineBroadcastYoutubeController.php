<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\ChangeBroadcastYoutubeLink;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastHostView;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use SpeedPuzzling\Web\Value\YoutubeVideoId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "YouTube stream" on the Broadcast's director page (venue-parts.md §3 "As built: B", design §6.4): `{url}` = the link of
 * the organiser's stream (a watch link - never a stream key), `""` = no stream. Only a link with a video id is taken
 * (YoutubeVideoId: 422 `not_youtube` otherwise); one plain watch link is kept. Refused while the Broadcast is off (409
 * `broadcast_off`). The answer = the card's new `youtube` (BroadcastHostView::youtube()): the link and, while it exists,
 * the address of "Watch the broadcast".
 */
final class OnlineBroadcastYoutubeController extends AbstractController
{
    public function __construct(
        private readonly StageHostApi $api,
        private readonly BroadcastHostView $broadcastHostView,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/youtube',
            'en' => '/en/online-competitions/{competitionId}/broadcast/youtube',
            'es' => '/es/online-competitions/{competitionId}/broadcast/youtube',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/youtube',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/youtube',
            'de' => '/de/online-competitions/{competitionId}/broadcast/youtube',
        ],
        name: 'online_broadcast_youtube',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $playerId = $this->api->authorise($request, $competitionId, write: true);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $competitionId = strtolower($competitionId);
        $body = OfficialResultsApi::bodyOrEmpty($request);
        $link = is_string($body['url'] ?? null) ? trim($body['url']) : '';
        $video = YoutubeVideoId::fromLink($link);

        if ($link !== '' && $video === null) {
            return self::noStore(OfficialResultsApi::json([
                'error' => 'not_youtube',
                'message' => $this->translator->trans('online_broadcast.youtube.not_youtube'),
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY));
        }

        try {
            $this->messageBus->dispatch(new ChangeBroadcastYoutubeLink($competitionId, $playerId, $video?->id));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineStageRefused) {
                return self::noStore(OfficialResultsApi::json([
                    'error' => $previous->refusal->value,
                    'message' => $this->translator->trans($previous->refusal->translationKey()),
                ], JsonResponse::HTTP_CONFLICT));
            }

            throw $failed;
        }

        return self::noStore(OfficialResultsApi::json(['youtube' => $this->broadcastHostView->youtube($competitionId)]));
    }

    private static function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
