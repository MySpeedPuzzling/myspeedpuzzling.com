<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\LiveVideoRoom;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\RecordLiveVideoRoom;
use SpeedPuzzling\Web\Repository\LiveVideoRoomRepository;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The RealtimeKit meeting of a live video room (docs/features/online-competitions/venue.md §2.3), made on the first need
 * and stored (LiveVideoRoom). Two devices asking at once: one makes the meeting under the scope's lock, the other finds
 * it stored when it gets the lock. Called outside any transaction (a key request): the RealtimeKit call waits for the
 * API, the room is written by its own message.
 */
final readonly class LiveVideoRooms
{
    public const float LOCK_TTL_SECONDS = 15.0;

    public function __construct(
        private LiveVideoRoomRepository $liveVideoRoomRepository,
        private RealtimeKitApi $realtimeKitApi,
        private MessageBusInterface $messageBus,
        private LockFactory $lockFactory,
    ) {
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function roomOf(Competition $competition, LiveVideoScope $scope): LiveVideoRoom
    {
        $room = $this->liveVideoRoomRepository->ofScope($scope->value);

        if ($room !== null) {
            return $room;
        }

        $lock = $this->lockFactory->createLock('live-video-room-' . $scope->value, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);

        try {
            $room = $this->liveVideoRoomRepository->ofScope($scope->value);

            if ($room !== null) {
                return $room;
            }

            $meetingId = $this->realtimeKitApi->createMeeting(self::title($scope));
            $this->messageBus->dispatch(new RecordLiveVideoRoom(
                roomId: Uuid::uuid7()->toString(),
                competitionId: $competition->id->toString(),
                scope: $scope->value,
                kind: $scope->kind,
                providerMeetingId: $meetingId,
            ));
        } finally {
            $lock->release();
        }

        return $this->liveVideoRoomRepository->ofScope($scope->value) ?? throw RealtimeKitRequestFailed::unexpected('roomOf');
    }

    /**
     * The meeting's title at RealtimeKit - ids only, no event or person names leave us
     */
    private static function title(LiveVideoScope $scope): string
    {
        return 'msp ' . $scope->value;
    }
}
