<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\NameWholeTeam;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Services\WholeTeams;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Also after the names of its people are settled: until the last day for changes.
 */
#[AsMessageHandler]
readonly final class NameWholeTeamHandler
{
    public function __construct(
        private WholeTeams $wholeTeams,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws WholeTeamRefused
     */
    public function __invoke(NameWholeTeam $message): void
    {
        $now = $this->clock->now();
        [$registration, $entry] = $this->wholeTeams->placeOf($message->actor);
        $this->wholeTeams->mustTakeChanges($registration->round, $entry, $now);
        $name = WholeTeams::readTeamName($message->name);

        if ($registration->team === null || $registration->team->name === $name) {
            return;
        }

        $registration->rename($name, $now);
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->actor->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
