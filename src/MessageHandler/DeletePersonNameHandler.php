<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\PlacesOfNameChangedMeanwhile;
use SpeedPuzzling\Web\Message\DeletePersonName;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetPlacesOfName;
use SpeedPuzzling\Web\Query\GetRankingRounds;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\DeletedNames\NamePlace;
use SpeedPuzzling\Web\Services\DeletedNames\DeletedNameKey;
use SpeedPuzzling\Web\Services\DeletedNames\StoredNames;
use SpeedPuzzling\Web\Value\ParticipantNames\DeletedName;
use SpeedPuzzling\Web\Value\ParticipantNames\NamePlaceKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The places are looked up again under the locks: what the admin saw a minute ago may have changed, and only what is
 * ticked and still there is touched.
 */
#[AsMessageHandler]
readonly final class DeletePersonNameHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private PlayerRepository $playerRepository,
        private GetPlacesOfName $getPlacesOfName,
        private DeletedNameKey $deletedNameKey,
        private StoredNames $storedNames,
        private GetRankingRounds $getRankingRounds,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     * @throws PlacesOfNameChangedMeanwhile
     *
     * @return list<string> the events whose people changed
     */
    public function __invoke(DeletePersonName $message): array
    {
        if ($message->competitionId !== null && $message->participantId !== null) {
            $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
            $key = $participant->deletedNameKey ?? $this->deletedNameKey->of($participant->name);
            $places = $this->getPlacesOfName->ofParticipant($message->participantId, $key);
            $ticked = $places->ticked($message->places);
        } else {
            $participant = null;
            $key = (string) $message->deletedNameKey;
            $places = $this->getPlacesOfName->ofName($key);
            $ticked = $places->fingerprint() === $message->fingerprint ? $places->only($message->places) : null;
        }

        if ($ticked === null) {
            throw new PlacesOfNameChangedMeanwhile();
        }

        if (!array_all($ticked, static fn (NamePlace $place): bool => $message->locks($place->competitionId, $place->leagueId))) {
            throw new PlacesOfNameChangedMeanwhile();
        }

        // Deleted before and found somewhere else since: it stays the same person
        $deletedName = $participant?->isNameDeleted() === true ? $participant->name : DeletedName::withTag(DeletedName::newTag());

        $this->storedNames->delete(
            $ticked,
            $this->deletedNameKey->finder($key),
            $key,
            $deletedName,
            $this->playerRepository->get($message->actingPlayerId),
            $this->clock->now(),
            // The copies kept with deleted and repaired results say no more whose they are than the name does
            everyPartnerIsThem: array_all($places->places, static fn (NamePlace $place): bool => $place->kind !== NamePlaceKind::PartnerOnResults || in_array($place, $ticked, true)),
        );

        $competitionIds = array_values(array_unique(array_filter([strtolower((string) $message->competitionId), ...array_column($ticked, 'competitionId')])));

        foreach ($competitionIds as $competitionId) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);

            foreach ($this->getRankingRounds->rankingsOfRounds($this->getRankingRounds->soloRoundsOf($competitionId)) as $ranking) {
                $this->messageBus->dispatch(new RecalculateRankingRound($ranking['leagueId'], $ranking['roundId']), [new DispatchAfterCurrentBusStamp()]);
            }
        }

        return $competitionIds;
    }
}
