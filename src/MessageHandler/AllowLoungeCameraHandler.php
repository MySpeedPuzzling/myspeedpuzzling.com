<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\AllowLoungeCamera;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host lifts "Stop camera" (venue-parts.md §4 "As built: F2"): the row becomes the person's own "off" - they turn the
 * camera on again themselves if they want, nothing turns it on by itself ("camera as it was" included). Logged.
 */
#[AsMessageHandler]
readonly final class AllowLoungeCameraHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(AllowLoungeCamera $message): void
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $camera = $this->onlineLoungeCameraRepository->of($message->scope, $participant->id->toString());

        // Turned off, not on: the person shows it again themselves - an Allow re-arming "camera as it was" turned their
        // camera on by itself (#1053 walk)
        if ($camera !== null && $camera->isStopped()) {
            $camera->allowAgain($this->clock->now());
        }

        $this->loungeLog->record($participant->competition, $message->scope, OnlineModerationActionType::AllowCamera, $message->hostPlayerId, $participant);
    }
}
