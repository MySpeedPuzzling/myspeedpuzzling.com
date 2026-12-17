<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LiveVideoRoom;
use SpeedPuzzling\Web\Message\RecordLiveVideoRoom;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LiveVideoRoomRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stores the meeting of a live video room. Its scope's room exists already (another request won the race - the callers
 * hold a lock, this is the safety net) = nothing is written.
 */
#[AsMessageHandler]
readonly final class RecordLiveVideoRoomHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private LiveVideoRoomRepository $liveVideoRoomRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordLiveVideoRoom $message): void
    {
        if ($this->liveVideoRoomRepository->ofScope($message->scope) !== null) {
            return;
        }

        $this->liveVideoRoomRepository->save(new LiveVideoRoom(
            id: Uuid::fromString($message->roomId),
            competition: $this->competitionRepository->get($message->competitionId),
            scope: $message->scope,
            kind: $message->kind,
            providerAppId: $message->providerAppId,
            providerMeetingId: $message->providerMeetingId,
            createdAt: $this->clock->now(),
        ));
    }
}
