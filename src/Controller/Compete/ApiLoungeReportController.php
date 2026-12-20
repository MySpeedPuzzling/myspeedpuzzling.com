<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ReportOnlineMessage;
use SpeedPuzzling\Web\MessageHandler\ReportOnlineMessageHandler;
use SpeedPuzzling\Web\Services\Lounge\LoungeParticipantApi;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Report" on somebody else's lounge message (venue-parts.md §4 "Chat") - `POST /api/compete/{token}/lounge/report`
 * `{id}` → `{id, done}` (200 refusals: `own`, `not_found`). The hosts' Reports block is told; a signed-in reporter's
 * report also reaches MySpeedPuzzling's admins at once (ReportOnlineMessageHandler).
 */
final class ApiLoungeReportController extends AbstractController
{
    public function __construct(
        private readonly LoungeParticipantApi $lounge,
        private readonly LoungeSignal $signal,
    ) {
    }

    #[Route(path: '/api/compete/{token}/lounge/report', name: 'compete_api_lounge_report', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $write = $this->lounge->write($request, $token);

        if ($write instanceof JsonResponse) {
            return $write;
        }

        [$access, $day, $body] = $write;
        $id = $body['id'] ?? null;

        if (!is_string($id)) {
            return $this->lounge->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $competitionId = $access->competition->id->toString();
        $result = $this->lounge->dispatch(new ReportOnlineMessage(
            reportId: Uuid::uuid7()->toString(),
            competitionId: $competitionId,
            messageId: $id,
            reporterParticipantId: $access->participant->id->toString(),
            scope: $day->scope,
            roundId: ($access->round ?? throw new \LogicException('A lounge day has a round'))->id->toString(),
        ), ['id' => strtolower($id)]);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        if ($result === ReportOnlineMessageHandler::ALREADY) {
            return $this->lounge->json(['id' => strtolower($id), 'done' => true, 'already' => true]);
        }

        $this->signal->hostsOnly($competitionId);

        return $this->lounge->json(['id' => strtolower($id), 'done' => true, 'already' => false]);
    }
}
