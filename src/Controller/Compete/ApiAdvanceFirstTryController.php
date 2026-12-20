<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\AnswerAdvanceFirstTry;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunApi;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Was this your first try?" of a solve recorded in advance, after it was sent (AnswerAdvanceFirstTry):
 * `{runId, firstTry}` → the state
 */
final class ApiAdvanceFirstTryController extends AbstractController
{
    public function __construct(
        private readonly AdvanceRunApi $advanceRunApi,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/api/compete/{token}/advance/{roundId}/first-try', name: 'compete_api_advance_first_try', methods: ['POST'])]
    public function __invoke(Request $request, string $token, string $roundId): JsonResponse
    {
        $access = $this->advanceRunApi->admit($request, $token, $roundId);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $runId = $access->runId();
        $firstTry = $access->body['firstTry'] ?? null;

        if ($runId === null || !is_bool($firstTry)) {
            return $this->advanceRunApi->invalid();
        }

        if (AdvanceRunState::asksFirstTry($access->participant) === false) {
            return $this->advanceRunApi->notOffered();
        }

        try {
            $this->messageBus->dispatch(new AnswerAdvanceFirstTry($access->competitionId, $access->roundId, $access->participant->id->toString(), $runId, $firstTry));
        } catch (OnlineAdvanceRefused | OnlineAdvanceRunNotFound $refused) {
            return $this->advanceRunApi->refused($access, $refused);
        }

        return $this->advanceRunApi->state($access);
    }
}
