<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\ChangeTeamPlaceName;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Value\WholeTeamRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Somebody picked from the suggestions keeps the name of their account: another person is written down in their place instead.
 */
#[AsMessageHandler]
readonly final class ChangeTeamPlaceNameHandler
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
    public function __invoke(ChangeTeamPlaceName $message): void
    {
        $now = $this->clock->now();
        [$registration, $captainsEntry] = $this->wholeTeams->ledBy($message->actor);
        $this->wholeTeams->mustTakeChanges($registration->round, $captainsEntry, $now);
        [$place] = $this->wholeTeams->writtenDown($registration, $message->participantId);
        $name = WholeTeams::readName($message->name);

        if ($place->takesAnotherName() === false) {
            throw new WholeTeamRefused(WholeTeamRefusal::NotYours);
        }

        if ($place->participant->name === $name) {
            return;
        }

        $place->rename($name, $now);
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->actor->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
