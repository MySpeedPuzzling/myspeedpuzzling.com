<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastSeatDoor;
use SpeedPuzzling\Web\Services\Broadcast\ProgramApi;
use SpeedPuzzling\Web\Services\Broadcast\ProgramState;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The names a commentator seat's page draws by - the program page's (ProgramState::people(): public forms only, a private
 * player under the event's name), never the hosts' cards
 */
final class OnlineBroadcastSeatPeopleController extends AbstractController
{
    public function __construct(
        private readonly BroadcastSeatDoor $door,
        private readonly ProgramState $programState,
    ) {
    }

    #[Route(path: '/broadcast-seat/{token}/people', name: 'online_broadcast_seat_people', methods: ['GET'])]
    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/komentator/lide',
            'en' => '/en/online-competitions/{competitionId}/broadcast/seat/people',
            'es' => '/es/online-competitions/{competitionId}/broadcast/seat/people',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/seat/people',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/seat/people',
            'de' => '/de/online-competitions/{competitionId}/broadcast/seat/people',
        ],
        name: 'online_broadcast_host_seat_people',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, null|string $token = null, null|string $competitionId = null): JsonResponse
    {
        $context = $this->door->open($request, $token, $competitionId, write: false);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        return ProgramApi::private(OfficialResultsApi::json($this->programState->people($context->program)));
    }
}
