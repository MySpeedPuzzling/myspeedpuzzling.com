<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\RemoveBroadcastSeat;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastHostView;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastSeatKeys;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Remove" on a commentator seat (RemoveBroadcastSeat): the seat ends, its link and page stop at once (404 - the page
 * says it was taken off the broadcast), and its participant leaves the day's hall at RealtimeKit (BroadcastSeatKeys,
 * after the transaction). `{day, seatId}`, answers the director's state.
 */
final class OnlineBroadcastSeatRemoveController extends AbstractController
{
    public function __construct(
        private readonly StageHostApi $api,
        private readonly StageDays $stageDays,
        private readonly MessageBusInterface $messageBus,
        private readonly OnlineBroadcastSeatRepository $seatRepository,
        private readonly BroadcastSeatKeys $seatKeys,
        private readonly BroadcastHostView $view,
        private readonly StageSignal $signal,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/odebrat-komentatora',
            'en' => '/en/online-competitions/{competitionId}/broadcast/remove-seat',
            'es' => '/es/online-competitions/{competitionId}/broadcast/remove-seat',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/remove-seat',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/remove-seat',
            'de' => '/de/online-competitions/{competitionId}/broadcast/remove-seat',
        ],
        name: 'online_broadcast_seat_remove',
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

        $competitionId = strtolower($competitionId);
        $day = $this->stageDays->ofScope($competitionId, is_string($body['day'] ?? null) ? $body['day'] : '');
        $seatId = is_string($body['seatId'] ?? null) && Uuid::isValid($body['seatId']) ? strtolower($body['seatId']) : null;

        if ($day === null || $seatId === null) {
            return OfficialResultsApi::error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $seat = $this->seatRepository->activeOfCompetition($competitionId, $seatId);

        try {
            $this->messageBus->dispatch(new RemoveBroadcastSeat($competitionId, $seatId, $playerId));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineStageRefused) {
                return OfficialResultsApi::json([
                    'error' => $previous->refusal->value,
                    'message' => $this->translator->trans($previous->refusal->translationKey()),
                ], JsonResponse::HTTP_CONFLICT);
            }

            throw $failed;
        }

        if ($seat !== null) {
            $this->seatKeys->removeFromHall($seat);
        }

        $this->signal->broadcastChanged($day);

        return OfficialResultsApi::json($this->view->of($day, $this->stageDays->allOf($competitionId), $playerId));
    }
}
