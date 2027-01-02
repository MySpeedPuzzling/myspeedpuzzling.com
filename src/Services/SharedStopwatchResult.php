<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\FinishSharedStopwatch;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One clock on several phones is over with the first result saved from it. The result is there already when this is asked, and it never
 * throws: an error page in the place of the usual answer would make people save it once more
 */
readonly final class SharedStopwatchResult
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private ManagerRegistry $doctrine,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Any other stopwatch than one on several phones is left as it is
     */
    public function finishes(string $stopwatchId, string $userId, string $timeId): void
    {
        if (Uuid::isValid($stopwatchId) === false) {
            return;
        }

        try {
            $this->messageBus->dispatch(new FinishSharedStopwatch(Uuid::fromString($stopwatchId), $userId, Uuid::fromString($timeId)));
        } catch (StopwatchNotFound) {
            // Deleted, or they have left it: nothing to finish any more
        } catch (\Throwable $exception) {
            // Not only the handler's: what the database refuses at the end of the transaction comes as it is, without Messenger around it
            $this->logger->warning('A stopwatch on several phones stays open after its result was saved', ['exception' => $exception]);
            $this->forgetWhatWasNotSaved();
        }
    }

    /**
     * The same request still writes after its answer (ResultEntrySubscriber). A flush that failed has closed the entity manager, and one
     * that is still open would save the finished stopwatch with the next message
     */
    private function forgetWhatWasNotSaved(): void
    {
        $manager = $this->doctrine->getManager();

        if ($manager instanceof EntityManagerInterface && $manager->isOpen() === false) {
            $this->doctrine->resetManager();
        } else {
            $manager->clear();
        }
    }
}
