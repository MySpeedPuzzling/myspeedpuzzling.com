<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\StartLeagueWizard;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Both messages run nested in this handler's transaction (each in its own savepoint): a refused league leaves no
 * series behind.
 */
#[AsMessageHandler]
readonly final class StartLeagueWizardHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private LeagueRepository $leagueRepository,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    public function __invoke(StartLeagueWizard $message): void
    {
        // Sent again (a double submit waited for the first one's lock): the league is there, nothing is created twice
        if ($this->leagueRepository->find($message->league->leagueId->toString()) !== null) {
            return;
        }

        if ($message->newSeries !== null) {
            $this->messageBus->dispatch($message->newSeries);

            // The player's rights were read earlier in this request (the page's home choices) - without the series just
            // created; CreateLeague checks them again
            $this->getCompetitionPermissions->reset();
        }

        $this->messageBus->dispatch($message->league);
    }
}
