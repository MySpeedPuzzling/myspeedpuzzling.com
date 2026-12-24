<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Services\Broadcast\ProgramAccess;
use SpeedPuzzling\Web\Services\Broadcast\ProgramApi;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Value\StageKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The program page's video key (LiveVideoKeys::program(), venue-parts.md §3 "As built: B"): a hidden viewer in the day's
 * hall, one participant per program link (Regenerate and "Broadcast" off delete it - ProgramKeys::removeOf()), its key
 * until the day's last round ended + 1 h, at most 6 h. Its `voices` are the program's own list of now (the page follows
 * the state's list after that), never the hall's. 404 for a link that does not open, `video_unavailable` 409 without
 * live video, `video_unreachable` 503 while RealtimeKit does not answer (the page tries again).
 */
final class OnlineProgramKeyController extends AbstractController
{
    public function __construct(
        private readonly ProgramAccess $programAccess,
        private readonly ProgramApi $programApi,
        private readonly OnlineStageView $onlineStageView,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/program/{token}/key', name: 'online_program_key', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refused = $this->programApi->refusal($token);

        if ($refused !== null) {
            return $refused;
        }

        $program = $this->programAccess->open($token, $request->query->getString('day'));

        if ($program === null) {
            return ProgramApi::notFound();
        }

        if ($this->liveVideoSettings->isAvailable() === false) {
            return ProgramApi::private(OfficialResultsApi::error('video_unavailable', JsonResponse::HTTP_CONFLICT));
        }

        $voices = $this->onlineStageView->forPublic($program->day, $program->competition, StageKind::Broadcast)['voices'] ?? [];

        try {
            $key = $this->liveVideoKeys->program($program->day->firstRound(), $voices, $program->tokenHash, $program->day->lastEndsAt);
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->log($e->isRoutine ? LogLevel::INFO : LogLevel::WARNING, 'The program page\'s video key could not be made', ['exception' => $e]);

            return ProgramApi::private(OfficialResultsApi::error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE));
        }

        return ProgramApi::private(OfficialResultsApi::json($key->toArray()));
    }
}
