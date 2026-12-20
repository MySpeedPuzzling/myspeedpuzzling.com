<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Message\RemoveFromLoungeTables;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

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
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RemoveFromLoungeTables $message): void
    {
        if ($this->liveVideoSettings->isAvailable() === false) {
            return;
        }

        $removals = [];

        foreach ($message->participantsByTable as $tableId => $participantIds) {
            $removals[] = new RemoveFromLiveVideo(competitionId: $message->competitionId, participantIds: $participantIds, scope: LiveVideoScope::table((string) $tableId)->value);
        }

        foreach ($message->hostsByTable as $tableId => $identities) {
            $removals[] = new RemoveFromLiveVideo(competitionId: $message->competitionId, participantIds: [], scope: LiveVideoScope::table((string) $tableId)->value, hostIdentities: $identities);
        }

        foreach ($message->closedTables as $tableId) {
            $removals[] = new RemoveFromLiveVideo(competitionId: $message->competitionId, participantIds: [], scope: LiveVideoScope::table($tableId)->value, everybody: true);
        }

        foreach ($removals as $removal) {
            try {
                $this->messageBus->dispatch($removal);
            } catch (\Throwable $exception) {
                $this->logger->warning('Could not take somebody out of a lounge table\'s video room', ['exception' => $exception]);
            }
        }
    }
}
