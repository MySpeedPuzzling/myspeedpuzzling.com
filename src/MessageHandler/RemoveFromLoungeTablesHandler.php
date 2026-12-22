<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\ForgetLiveVideoRoom;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Message\RemoveFromLoungeTables;
use SpeedPuzzling\Web\Repository\LiveVideoRoomRepository;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Results\LiveVideoRemoval;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * On the worker (`async`): one RemoveFromLiveVideo per table room - a failed call is retried by that message's own
 * RetryLiveVideoRemoval, one table's trouble never stops the next
 */
#[AsMessageHandler]
readonly final class RemoveFromLoungeTablesHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private LiveVideoSettings $liveVideoSettings,
        private OnlineTableRepository $onlineTableRepository,
        private LiveVideoRoomRepository $liveVideoRoomRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RemoveFromLoungeTables $message): void
    {
        if ($this->liveVideoSettings->isAvailable() === false) {
            return;
        }

        $removals = [];
        // Queued, so made later: whoever sits at that table again by then (sat down anew, let in - takeAgain()) keeps
        // their place in its room - only who is not sitting there now is taken out
        $sittingNow = [];

        foreach ($this->onlineTableRepository->seatsOf(array_map(strval(...), array_keys($message->participantsByTable))) as $seat) {
            if ($seat->participant !== null && $seat->isSitting()) {
                $sittingNow[strtolower($seat->table->id->toString())][strtolower($seat->participant->id->toString())] = true;
            }
        }

        foreach ($message->participantsByTable as $tableId => $participantIds) {
            $gone = array_values(array_filter(
                $participantIds,
                static fn (string $participantId): bool => !isset($sittingNow[strtolower((string) $tableId)][strtolower($participantId)]),
            ));

            if ($gone !== []) {
                $removals[] = new RemoveFromLiveVideo(competitionId: $message->competitionId, participantIds: $gone, scope: LiveVideoScope::table((string) $tableId)->value);
            }
        }

        foreach ($message->hostsByTable as $tableId => $identities) {
            $removals[] = new RemoveFromLiveVideo(competitionId: $message->competitionId, participantIds: [], scope: LiveVideoScope::table((string) $tableId)->value, hostIdentities: $identities);
        }

        foreach ($removals as $removal) {
            try {
                $this->messageBus->dispatch($removal);
            } catch (\Throwable $exception) {
                $this->logger->warning('Could not take somebody out of a lounge table\'s video room', ['exception' => $exception]);
            }
        }

        // A closed table (tidied, its opener left at once, a host's Close - read here, whoever queued it): everybody out of
        // its room, then the room is forgotten, so no `live_video_room` row stays behind for a table nobody can sit at.
        // The meeting itself needs no ending: RealtimeKit bills only participants' minutes in it, and nobody is left
        // (a failed deletion keeps the room - its retry needs the member row; the 7-day prune forgets it then)
        $closed = array_fill_keys(array_map(strtolower(...), $message->closedTables), true);

        foreach ([...array_keys($message->participantsByTable), ...array_keys($message->hostsByTable)] as $tableId) {
            $table = $this->onlineTableRepository->find((string) $tableId);

            if ($table !== null && $table->closedAt !== null) {
                $closed[strtolower((string) $tableId)] = true;
            }
        }

        foreach (array_keys($closed) as $tableId) {
            $scope = LiveVideoScope::table((string) $tableId)->value;

            try {
                $result = $this->messageBus->dispatch(new RemoveFromLiveVideo(competitionId: $message->competitionId, participantIds: [], scope: $scope, everybody: true))
                    ->last(HandledStamp::class)?->getResult();
                $room = $this->liveVideoRoomRepository->ofScope($scope);

                if ($result instanceof LiveVideoRemoval && $result->failed === 0 && $room !== null) {
                    $this->messageBus->dispatch(new ForgetLiveVideoRoom($room->id->toString()));
                }
            } catch (\Throwable $exception) {
                $this->logger->warning('Could not empty the video room of a closed lounge table', ['exception' => $exception]);
            }
        }
    }
}
