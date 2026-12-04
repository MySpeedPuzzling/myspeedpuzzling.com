<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\RemoveLeagueEntrant;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantTicketRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A team with a ticket becomes a tombstone (`removed_at`; links and tickets stay, so a re-import does not bring it
 * back); one without a ticket is deleted, its links cascade (Q13). The results stay on the events.
 */
#[AsMessageHandler]
readonly final class RemoveLeagueEntrantHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantTicketRepository $leagueEntrantTicketRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueEntrantNotFound
     */
    public function __invoke(RemoveLeagueEntrant $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $entrant = $this->leagueEntrantRepository->getOfLeague($league, $message->entrantId);

        if ($this->leagueEntrantTicketRepository->ofEntrant($entrant) !== []) {
            $entrant->remove($this->clock->now());

            return;
        }

        $this->leagueEntrantRepository->delete($entrant);
    }
}
