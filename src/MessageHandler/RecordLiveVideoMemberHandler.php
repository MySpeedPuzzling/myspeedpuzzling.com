<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LiveVideoMember;
use SpeedPuzzling\Web\Entity\LiveVideoRoom;
use SpeedPuzzling\Web\Message\RecordLiveVideoMember;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stores somebody's participant in a live video room. Theirs exists already (the callers hold a lock, this is the
 * safety net) = nothing is written; the caller deletes the participant it made at RealtimeKit then (RealtimeKitKeys).
 *
 * @return bool whether this participant is the stored one
 */
#[AsMessageHandler]
readonly final class RecordLiveVideoMemberHandler
{
    public function __construct(
        private LiveVideoMemberRepository $liveVideoMemberRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordLiveVideoMember $message): bool
    {
        $room = $this->entityManager->find(LiveVideoRoom::class, $message->roomId);

        if ($room === null || $this->liveVideoMemberRepository->ofRoom($room, $message->customParticipantId) !== null) {
            return false;
        }

        $this->liveVideoMemberRepository->save(new LiveVideoMember(
            id: Uuid::fromString($message->memberId),
            room: $room,
            customParticipantId: $message->customParticipantId,
            providerParticipantId: $message->providerParticipantId,
            role: $message->role,
            createdAt: $this->clock->now(),
        ));

        return true;
    }
}
