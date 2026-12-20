<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\StartAdvanceRun;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunApi;
use SpeedPuzzling\Web\Value\OnlineHeartbeat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Start": the server's clock, 10 seconds from now (StartAdvanceRun) → the state with `run.startedAtMs`
 */
final class ApiAdvanceStartController extends AbstractController
{
    public function __construct(
        private readonly AdvanceRunApi $advanceRunApi,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/api/compete/{token}/advance/{roundId}/start', name: 'compete_api_advance_start', methods: ['POST'])]
    public function __invoke(Request $request, string $token, string $roundId): JsonResponse
    {
        $access = $this->advanceRunApi->admit($request, $token, $roundId);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $runId = $access->runId();
        $deviceId = OnlineHeartbeat::deviceId($access->body['deviceId'] ?? null);

        if ($runId === null || $deviceId === null) {
            return $this->advanceRunApi->invalid();
        }

        try {
            $this->messageBus->dispatch(new StartAdvanceRun($access->competitionId, $access->roundId, $access->participant->id->toString(), $runId, $deviceId));
        } catch (OnlineAdvanceRefused | OnlineAdvanceRunNotFound $refused) {
            return $this->advanceRunApi->refused($access, $refused);
        }

        return $this->advanceRunApi->state($access);
    }
}
