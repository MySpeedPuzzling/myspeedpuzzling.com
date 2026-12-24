<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CommentatorSeatClosed;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastSeatDoor;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastSeatState;
use SpeedPuzzling\Web\Services\Broadcast\ProgramApi;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A commentator seat's key to its day's hall (LiveVideoKeys::commentator(): `k:{publicId}`, a host's seat `host`, a link
 * seat `puzzler`), hearing the program's voices but its own (BroadcastSeatState::voices()). Refused (404) once the seat
 * is removed or "Broadcast" is off; 409 without live video. A host's door needs the CSRF header (a write).
 */
final class OnlineBroadcastSeatKeyController extends AbstractController
{
    public function __construct(
        private readonly BroadcastSeatDoor $door,
        private readonly BroadcastSeatState $seatState,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/broadcast-seat/{token}/key', name: 'online_broadcast_seat_key', methods: ['POST'])]
    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/komentator/klic',
            'en' => '/en/online-competitions/{competitionId}/broadcast/seat/key',
            'es' => '/es/online-competitions/{competitionId}/broadcast/seat/key',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/seat/key',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/seat/key',
            'de' => '/de/online-competitions/{competitionId}/broadcast/seat/key',
        ],
        name: 'online_broadcast_host_seat_key',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, null|string $token = null, null|string $competitionId = null): JsonResponse
    {
        $context = $this->door->open($request, $token, $competitionId, write: true);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        if ($this->liveVideoSettings->isAvailable() === false) {
            return ProgramApi::private(OfficialResultsApi::error('video_unavailable', JsonResponse::HTTP_CONFLICT));
        }

        try {
            $key = $this->liveVideoKeys->commentator($context->seat, $context->program->day->firstRound(), $this->seatState->voices($context));
        } catch (CommentatorSeatClosed) {
            // Removed or "Broadcast" off meanwhile: as the door answers a closed seat
            return ProgramApi::notFound();
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->log($e->isRoutine ? LogLevel::INFO : LogLevel::WARNING, 'A commentator seat\'s video key could not be made', ['exception' => $e]);

            return ProgramApi::private(OfficialResultsApi::error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE));
        }

        return ProgramApi::private(OfficialResultsApi::json($key->toArray()));
    }
}
