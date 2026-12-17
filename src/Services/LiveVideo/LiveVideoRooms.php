<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\LiveVideoRoom;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\ForgetLiveVideoRoom;
use SpeedPuzzling\Web\Message\RecordLiveVideoRoom;
use SpeedPuzzling\Web\Repository\LiveVideoRoomRepository;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The RealtimeKit meeting of a live video room (docs/features/online-competitions/venue.md §2.3), made on the first need
 * and stored (LiveVideoRoom). Called outside any transaction (a key request): the RealtimeKit call waits for the API,
 * the room is written by its own message.
 *
 * - Many phones asking at once: one makes the meeting under the scope's lock, the others are refused as busy at once and
 *   ask again (the pages do) - nobody queues behind a slow API. A creation that failed is not tried again for a few
 *   seconds (RealtimeKitPause).
 * - A room of another app (REALTIMEKIT_APP_ID changed) or one RealtimeKit no longer knows (replace()) is forgotten with
 *   its participants and made anew - never because of a 404 alone (RealtimeKitApi::meetingExists()).
 */
final readonly class LiveVideoRooms
{
    public function __construct(
        private LiveVideoRoomRepository $liveVideoRoomRepository,
        private RealtimeKitApi $realtimeKitApi,
        private RealtimeKitSettings $settings,
        private RealtimeKitPause $pause,
        private LiveVideoLocks $locks,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function roomOf(Competition $competition, LiveVideoScope $scope): LiveVideoRoom
    {
        $room = $this->liveVideoRoomRepository->ofScope($scope->value);

        return $room !== null && $this->isOfThisApp($room) ? $room : $this->make($competition, $scope, null);
    }

    /**
     * The room anew, after RealtimeKit answered 404 about it - or null when the meeting is there and something else was
     * missing (a role that was never created): making meetings would not help
     *
     * @throws RealtimeKitRequestFailed
     */
    public function replace(Competition $competition, LiveVideoScope $scope, LiveVideoRoom $gone): null|LiveVideoRoom
    {
        if ($this->realtimeKitApi->meetingExists($gone->providerMeetingId)) {
            return null;
        }

        return $this->make($competition, $scope, $gone->id->toString());
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    private function make(Competition $competition, LiveVideoScope $scope, null|string $goneId): LiveVideoRoom
    {
        $this->pause->check('roomOf', $scope->value);
        $lock = $this->locks->take('roomOf', 'room-' . $scope->value);

        try {
            $stored = $this->liveVideoRoomRepository->ofScope($scope->value);

            // Another request made it meanwhile
            if ($stored !== null && $stored->id->toString() !== $goneId && $this->isOfThisApp($stored)) {
                return $stored;
            }

            try {
                $meetingId = $this->realtimeKitApi->createMeeting(self::title($scope));
            } catch (RealtimeKitRequestFailed $e) {
                $this->pause->start($scope->value);

                throw $e;
            }

            if ($stored !== null) {
                $this->logger->info('A live video room RealtimeKit does not know any more is made anew', [
                    'room_id' => $stored->id->toString(),
                    'scope' => $scope->value,
                ]);
                $this->messageBus->dispatch(new ForgetLiveVideoRoom($stored->id->toString()));
            }

            $this->messageBus->dispatch(new RecordLiveVideoRoom(
                roomId: Uuid::uuid7()->toString(),
                competitionId: $competition->id->toString(),
                scope: $scope->value,
                kind: $scope->kind,
                providerAppId: $this->settings->appId(),
                providerMeetingId: $meetingId,
            ));
        } finally {
            $lock->release();
        }

        return $this->liveVideoRoomRepository->ofScope($scope->value) ?? throw RealtimeKitRequestFailed::unexpected('roomOf');
    }

    private function isOfThisApp(LiveVideoRoom $room): bool
    {
        return $room->providerAppId === $this->settings->appId();
    }

    /**
     * The meeting's title at RealtimeKit - ids only, no event or person names leave us
     */
    private static function title(LiveVideoScope $scope): string
    {
        return 'msp ' . $scope->value;
    }
}
