<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantLinking;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetOwnPaidRegistration;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTimeProposalRepository;
use SpeedPuzzling\Web\Results\RoundsUnderAnotherName;
use SpeedPuzzling\Web\Results\RoundUnderAnotherName;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * The places in rounds that have begun go along when somebody takes over another name of the event (docs/features/
 * competitions-management/participant-linking.md "Rounds when somebody takes over another name"). The entry stays the same
 * row - its table, its pair or team, its captaincy and division, a time that waits for the judge - and so does whatever a
 * judge or an organiser has open on it. Which places these are: GetRoundsUnderAnotherName. Under the event's lock.
 */
readonly final class RoundsGoingAlong
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionTimeProposalRepository $timeProposalRepository,
        private RoundRegistrations $roundRegistrations,
        private GetRoundRegistrations $getRoundRegistrations,
        private GetOwnPaidRegistration $getOwnPaidRegistration,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<RoundUnderAnotherName> $goingAlong of the player - those of other rows of theirs are left alone
     */
    public function take(CompetitionParticipant $from, CompetitionParticipant $to, array $goingAlong): void
    {
        $this->roundRegistrations->goOnInTeamsAs($from, $to);
        $there = $this->roundsOf($to);
        $entries = [];

        foreach ($this->participantRoundRepository->ofParticipant($from->id->toString()) as $entry) {
            $roundId = $entry->round->id->toString();

            if (isset($there[$roundId]) === false && array_any($goingAlong, static fn (RoundUnderAnotherName $round): bool => $round->entryId === $entry->id->toString())) {
                $entries[$roundId] = $entry;
            }
        }

        $this->move($from, $to, array_values($entries));
    }

    /**
     * @param list<CompetitionParticipantRound> $entries of $from, in rounds where $to has none
     */
    public function move(CompetitionParticipant $from, CompetitionParticipant $to, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        // First: what pays for a place is told by the places the old row still has
        $this->roundRegistrations->movePlacesOfBegunRounds($from, $to, array_map(static fn (CompetitionParticipantRound $entry): string => $entry->round->id->toString(), $entries));

        $this->roundRegistrations->entriesChanged([], $entries, teamsStay: true);

        foreach ($entries as $entry) {
            $entry->handOverTo($to);
        }

        foreach ($this->timeProposalRepository->ofEntriesSentBy($from, array_map(static fn (CompetitionParticipantRound $entry): RoundEntryRef => $entry->team !== null ? RoundEntryRef::team($entry->team->id->toString()) : $entry->entryRef(), $entries)) as $proposal) {
            $proposal->senderGoesOnAs($to);
        }

        // Whether the old row is still used is asked of the database next (CompetitionSelfJoin)
        $this->entityManager->flush();
        $this->roundRegistrations->entriesMade(...$entries);
    }

    /**
     * Whether something they paid is lost with the old row, so that their explicit yes is needed (`release_paid`): not what
     * pays for a place that goes along
     *
     * @param null|string $toId null = they have not picked the name yet
     */
    public function leavesAPaymentBehind(string $competitionId, string $playerId, null|string $toId, RoundsUnderAnotherName $rounds): bool
    {
        if ($this->getOwnPaidRegistration->isHeldBy($playerId, $competitionId, $toId) === false) {
            return false;
        }

        $there = $toId !== null ? $this->roundsOf($this->participantRepository->get($toId)) : [];
        $alongOf = [];

        foreach ($rounds->goingAlong as $round) {
            if (isset($there[$round->roundId]) === false) {
                $alongOf[$round->participantId][] = $round->roundId;
                // Two rows of theirs in one round: only the first place goes along
                $there[$round->roundId] = true;
            }
        }

        if ($alongOf === []) {
            return true;
        }

        foreach ($this->participantRepository->findByIds(array_values($this->getCompetitionParticipants->getPlayerConnections($competitionId, $playerId))) as $row) {
            if ($row->id->toString() === $toId) {
                continue;
            }

            if ($row->competition->takesRegistrationsByRound() === false) {
                // Paid for the event, not for a round
                return true;
            }

            $theirs = $this->getRoundRegistrations->ofParticipant($competitionId, $row->id->toString());

            if ($theirs->paidAhead !== []) {
                return true;
            }

            foreach (array_diff_key($theirs->rounds, array_flip($alongOf[$row->id->toString()] ?? [])) as $registrant) {
                if ($registrant->payment !== null && ($row->source === ParticipantSource::SelfJoined || $registrant->registeredAt !== null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<string, true> round id => they have a place in it
     */
    private function roundsOf(CompetitionParticipant $participant): array
    {
        $rounds = [];

        foreach ($this->participantRoundRepository->ofParticipant($participant->id->toString()) as $entry) {
            $rounds[$entry->round->id->toString()] = true;
        }

        return $rounds;
    }
}
