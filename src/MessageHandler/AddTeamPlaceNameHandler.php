<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\AddTeamPlaceName;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Value\WholeTeamRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A name for a place of the pair or team that nobody has yet. The place was taken with the others, so no limit is asked: only
 * whether one of them is still without a name.
 */
#[AsMessageHandler]
readonly final class AddTeamPlaceNameHandler
{
    public function __construct(
        private WholeTeams $wholeTeams,
        private RoundRegistrations $roundRegistrations,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws WholeTeamRefused
     */
    public function __invoke(AddTeamPlaceName $message): void
    {
        $now = $this->clock->now();
        [$registration, $captainsEntry] = $this->wholeTeams->ledBy($message->actor);
        $this->wholeTeams->mustTakeChanges($registration->round, $captainsEntry, $now);
        $teammate = $this->wholeTeams->readTeammate($registration->round->competition, $message->name, $message->pickedPlayerId, $message->actor->playerId);
        assert($registration->team !== null);
        $people = array_filter($this->participantRoundRepository->findByTeam($registration->team), static fn (CompetitionParticipantRound $entry): bool => $entry->participant->isDeleted() === false);
        $picked = $message->pickedPlayerId !== null ? strtolower($message->pickedPlayerId) : null;

        foreach ($people as $entry) {
            // Sent twice, or somebody who is in it already
            if (mb_strtolower($entry->participant->name) === mb_strtolower($teammate->name) || ($picked !== null && $entry->participant->player?->id->toString() === $picked)) {
                throw new WholeTeamRefused(WholeTeamRefusal::AlreadyIn);
            }
        }

        if (count($people) >= $registration->places) {
            throw new WholeTeamRefused(WholeTeamRefusal::NoFreePlace);
        }

        $this->roundRegistrations->addTeammate($registration, $captainsEntry->participant, $teammate, $now);
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->actor->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
