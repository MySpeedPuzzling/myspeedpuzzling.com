<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastSeatDoor;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastSeatState;
use SpeedPuzzling\Web\Services\Broadcast\ProgramApi;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A commentator seat's state (BroadcastSeatState, venue-parts.md §3 "As built: B" B3): the program page's public answer
 * and `me`. 404 once the seat is removed or "Broadcast" is off - the page says the seat was taken off the broadcast.
 */
final class OnlineBroadcastSeatStateController extends AbstractController
{
    public function __construct(
        private readonly BroadcastSeatDoor $door,
        private readonly BroadcastSeatState $seatState,
    ) {
    }

    #[Route(path: '/broadcast-seat/{token}/state', name: 'online_broadcast_seat_state', methods: ['GET'])]
    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/komentator/stav',
            'en' => '/en/online-competitions/{competitionId}/broadcast/seat/state',
            'es' => '/es/online-competitions/{competitionId}/broadcast/seat/state',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/seat/state',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/seat/state',
            'de' => '/de/online-competitions/{competitionId}/broadcast/seat/state',
        ],
        name: 'online_broadcast_host_seat_state',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, null|string $token = null, null|string $competitionId = null): JsonResponse
    {
        $context = $this->door->open($request, $token, $competitionId, write: false);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        return ProgramApi::private(OfficialResultsApi::json($this->seatState->of($context)));
    }
}
