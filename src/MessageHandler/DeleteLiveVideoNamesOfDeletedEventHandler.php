<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\DeleteLiveVideoNamesOfDeletedEvent;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoNamesRemoval;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every meeting gets its try, then a failure fails the message: Messenger asks again, and who is gone already costs
 * nothing
 */
#[AsMessageHandler]
readonly final class DeleteLiveVideoNamesOfDeletedEventHandler
{
    public function __construct(
        private LiveVideoNamesRemoval $liveVideoNamesRemoval,
    ) {
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function __invoke(DeleteLiveVideoNamesOfDeletedEvent $message): void
    {
        $failure = null;

        foreach ($message->meetingIds as $meetingId) {
            try {
                $this->liveVideoNamesRemoval->from($meetingId);
            } catch (RealtimeKitRequestFailed $e) {
                if ($e->concernsEveryCall()) {
                    throw $e;
                }

                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}
