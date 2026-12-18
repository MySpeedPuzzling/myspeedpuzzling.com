<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LiveVideoMember;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\RecordLiveVideoMember;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use SpeedPuzzling\Web\Repository\LiveVideoRoomRepository;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitApi;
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
        private LiveVideoRoomRepository $liveVideoRoomRepository,
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordLiveVideoMember $message): bool
    {
        // Read anew: the room may have been made anew meanwhile (ForgetLiveVideoRoom)
        $room = $this->liveVideoRoomRepository->findForShare($message->roomId);

        if ($room === null || $this->liveVideoMemberRepository->ofRoom($room, $message->customParticipantId) !== null) {
            return false;
        }

        try {
            $participant = $message->participantId === null ? null : $this->competitionParticipantRepository->get($message->participantId);
        } catch (CompetitionParticipantNotFound) {
            // Removed from the event while the key was being made
            return false;
        }

        $this->liveVideoMemberRepository->save(new LiveVideoMember(
            id: Uuid::fromString($message->memberId),
            room: $room,
            customParticipantId: $message->customParticipantId,
            providerParticipantId: $message->providerParticipantId,
            role: $message->role,
            nameHash: hash('xxh128', RealtimeKitApi::NEUTRAL_NAME),
            createdAt: $this->clock->now(),
            participant: $participant,
            day: $message->day === null ? null : new DateTimeImmutable($message->day),
        ));

        return true;
    }
}
