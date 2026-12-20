<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\SendAdvanceRun;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Send" of a solve recorded in advance (SendAdvanceRun): `{runId, note, firstTry}` → the state
 */
final class ApiAdvanceSendController extends AbstractController
{
    public function __construct(
        private readonly AdvanceRunApi $advanceRunApi,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/api/compete/{token}/advance/{roundId}/send', name: 'compete_api_advance_send', methods: ['POST'])]
    public function __invoke(Request $request, string $token, string $roundId): JsonResponse
    {
        $access = $this->advanceRunApi->admit($request, $token, $roundId);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $runId = $access->runId();
        $note = $access->body['note'] ?? null;
        $firstTry = $access->body['firstTry'] ?? null;

        if ($runId === null || ($firstTry !== null && !is_bool($firstTry)) || ($note !== null && (!is_string($note) || str_contains($note, "\0") || mb_check_encoding($note, 'UTF-8') === false))) {
            return $this->advanceRunApi->invalid();
        }

        try {
            $this->messageBus->dispatch(new SendAdvanceRun($access->competitionId, $access->roundId, $access->participant->id->toString(), $runId, $note, $firstTry));
        } catch (OnlineAdvanceRefused | OnlineAdvanceRunNotFound $refused) {
            return $this->advanceRunApi->refused($access, $refused);
        }

        return $this->advanceRunApi->state($access);
    }
}
