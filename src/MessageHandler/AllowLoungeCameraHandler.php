<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\AllowLoungeCamera;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host lifts "Stop camera" (venue-parts.md §4 "As built: F2"): the stopped row goes - the person turns the camera on
 * again themselves if they want. Logged.
 */
#[AsMessageHandler]
readonly final class AllowLoungeCameraHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
        private LoungeLog $loungeLog,
    ) {
    }

    public function __invoke(AllowLoungeCamera $message): void
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $camera = $this->onlineLoungeCameraRepository->of($message->scope, $participant->id->toString());

        if ($camera !== null && $camera->isShown() === false) {
            $this->onlineLoungeCameraRepository->delete($camera);
        }

        $this->loungeLog->record($participant->competition, $message->scope, OnlineModerationActionType::AllowCamera, $message->hostPlayerId, $participant);
    }
}
