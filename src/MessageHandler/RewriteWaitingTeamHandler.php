<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\RewriteWaitingTeam;
use SpeedPuzzling\Web\Services\WholeTeams;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Nobody of it is on the event's lists yet, so only what was written down changes. Their turn in the queue stays.
 */
#[AsMessageHandler]
readonly final class RewriteWaitingTeamHandler
{
    public function __construct(
        private WholeTeams $wholeTeams,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws WholeTeamRefused
     */
    public function __invoke(RewriteWaitingTeam $message): void
    {
        $registration = $this->wholeTeams->waitingOf($message->actor);
        $this->wholeTeams->mustTakeChanges($registration->round, null, $this->clock->now());

        $registration->writeDown($this->wholeTeams->readTeam($registration->round->competition, $registration->places, $message->team, $message->actor->playerId));
    }
}
