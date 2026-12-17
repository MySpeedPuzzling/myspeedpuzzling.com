<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\ForgetLiveVideoRoom;
use SpeedPuzzling\Web\Message\PruneLiveVideoPeople;
use SpeedPuzzling\Web\Query\GetLiveVideoMeetings;
use SpeedPuzzling\Web\Results\PrunedLiveVideoPeople;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoPeopleRemoval;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitApi;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitSettings;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Room by room, the oldest first: everybody in its meeting is deleted at RealtimeKit (LiveVideoPeopleRemoval), then the
 * room is forgotten here with its participants - who each number was goes with them - so the next run does not ask about it again, and a key somebody asks for
 * later makes a new room, which a later run clears the same way. Bans stay: they are about the event, not the room.
 *
 * - Deleting a participant throws them out, so a room somebody is connected to waits for the next day.
 * - What RealtimeKit did not do waits for the next day too; a run logs it once, however many rooms there are. A failure
 *   that concerns every call (no answer, a refused token, too many requests) ends the run.
 * - No app configured (LiveKit carries the video, or there is none): nothing to do, quietly. Who carries the video today
 *   does not matter: people sent to RealtimeKit before a switch back still have to go.
 */
#[AsMessageHandler]
readonly final class PruneLiveVideoPeopleHandler
{
    // Cloudflare allows 1,200 calls in 5 minutes for everything together, and an event elsewhere may need its keys now
    public const int PARTICIPANTS_PER_RUN = 600;

    public function __construct(
        private GetLiveVideoMeetings $getLiveVideoMeetings,
        private LiveVideoPeopleRemoval $liveVideoPeopleRemoval,
        private RealtimeKitApi $realtimeKitApi,
        private RealtimeKitSettings $settings,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PruneLiveVideoPeople $message): PrunedLiveVideoPeople
    {
        if ($this->settings->isAvailable() === false) {
            return new PrunedLiveVideoPeople(0, 0);
        }

        $now = $this->clock->now();
        $meetings = $this->getLiveVideoMeetings->ofEventsEndedBefore($now->modify(sprintf('-%d days', max(1, $message->daysAfterEvent))), $now);
        $rooms = 0;
        $participants = 0;
        $failed = 0;
        $inUse = 0;
        $firstFailure = null;

        foreach ($meetings as $meeting) {
            if ($participants >= self::PARTICIPANTS_PER_RUN) {
                break;
            }

            try {
                if ($this->realtimeKitApi->liveParticipantCount($meeting->meetingId) > 0) {
                    $inUse++;

                    continue;
                }

                $participants += $this->liveVideoPeopleRemoval->from($meeting->meetingId);
            } catch (RealtimeKitRequestFailed $e) {
                $failed++;
                $firstFailure ??= $e;

                if ($e->concernsEveryCall()) {
                    break;
                }

                continue;
            }

            $this->messageBus->dispatch(new ForgetLiveVideoRoom($meeting->roomId));
            $rooms++;
        }

        if ($firstFailure !== null) {
            $this->logger->warning('People of ended events could not be deleted at RealtimeKit - the next run tries again', [
                'failed_rooms' => $failed,
                'exception' => $firstFailure,
            ]);
        }

        return new PrunedLiveVideoPeople(
            rooms: $rooms,
            participants: $participants,
            failed: $failed,
            inUse: $inUse,
            left: count($meetings) - $rooms - $failed - $inUse,
        );
    }
}
