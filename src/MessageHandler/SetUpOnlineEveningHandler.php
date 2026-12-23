<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SetUpOnlineEvening;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every message runs nested in this handler's transaction (each in its own savepoint), like the wizard's other
 * composites: whatever refuses rolls back the whole evening.
 */
#[AsMessageHandler]
readonly final class SetUpOnlineEveningHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private CompetitionRepository $competitionRepository,
    ) {
    }

    /**
     * @return bool false = the event was there already (the same page sent again) and nothing was written
     */
    public function __invoke(SetUpOnlineEvening $message): bool
    {
        // The page decided "new" before this message took the event's lock - a second submit of the same page (a double
        // tap, a resend) waited for the first one's commit and finds its event now
        if ($this->competitionRepository->has($message->competition->competitionId)) {
            return false;
        }

        $this->messageBus->dispatch($message->competition);

        foreach ($message->rounds as $round) {
            $this->messageBus->dispatch($round);
        }

        foreach ($message->puzzles as $puzzle) {
            $this->messageBus->dispatch($puzzle);
        }

        foreach ($message->reveals as $reveal) {
            $this->messageBus->dispatch($reveal);
        }

        $this->messageBus->dispatch($message->onlineTiming);

        foreach ([$message->publish, $message->publishIntoSeries, $message->moveToSeries] as $ending) {
            if ($ending !== null) {
                $this->messageBus->dispatch($ending);
            }
        }

        return true;
    }
}
