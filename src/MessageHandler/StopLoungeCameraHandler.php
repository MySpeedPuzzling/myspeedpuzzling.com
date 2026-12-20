<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineLoungeCamera;
use SpeedPuzzling\Web\Message\StopLoungeCamera;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's "Stop camera" (venue-parts.md §4 "As built: F2"): the row is kept as stopped (made stopped when the person
 * had none), so the person's own Camera - and "camera as it was" - is refused until a host allows it again. Logged.
 */
#[AsMessageHandler]
readonly final class StopLoungeCameraHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
        private PlayerRepository $playerRepository,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(StopLoungeCamera $message): void
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $host = $this->playerRepository->get($message->hostPlayerId);
        $now = $this->clock->now();
        $camera = $this->onlineLoungeCameraRepository->of($message->scope, $participant->id->toString());

        if ($camera === null) {
            $camera = new OnlineLoungeCamera(
                id: Uuid::uuid7(),
                competition: $participant->competition,
                scope: strtolower($message->scope),
                participant: $participant,
                customParticipantId: null,
                shownAt: $now,
            );
            $this->onlineLoungeCameraRepository->save($camera);
        }

        $camera->stopBy($host, $now);
        $this->loungeLog->record($participant->competition, $message->scope, OnlineModerationActionType::StopCamera, $message->hostPlayerId, $participant);
    }
}
