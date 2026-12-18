<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\DeleteLiveVideoPeopleOfDeletedEvent;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoPeopleRemoval;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every meeting gets its try, then a failure fails the message: Messenger asks again, and who is gone already costs
 * nothing
 */
#[AsMessageHandler]
readonly final class DeleteLiveVideoPeopleOfDeletedEventHandler
{
    public function __construct(
        private LiveVideoPeopleRemoval $liveVideoPeopleRemoval,
    ) {
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function __invoke(DeleteLiveVideoPeopleOfDeletedEvent $message): void
    {
        $failure = null;

        foreach ($message->meetingIds as $meetingId) {
            try {
                $this->liveVideoPeopleRemoval->from($meetingId);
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
