<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\FreeTeamPlace;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\WholeTeams;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The captain does it, so nobody is told.
 */
#[AsMessageHandler]
readonly final class FreeTeamPlaceHandler
{
    public function __construct(
        private WholeTeams $wholeTeams,
        private RoundRegistrations $roundRegistrations,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws WholeTeamRefused
     */
    public function __invoke(FreeTeamPlace $message): void
    {
        $now = $this->clock->now();
        [$registration, $captainsEntry] = $this->wholeTeams->ledBy($message->actor);
        $this->wholeTeams->mustTakeChanges($registration->round, $captainsEntry, $now);
        [$place, $entry] = $this->wholeTeams->writtenDown($registration, $message->participantId);

        $this->roundRegistrations->giveTeamPlacesUp($place->participant, [$entry], $now);
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->actor->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
