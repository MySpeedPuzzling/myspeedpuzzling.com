<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\VenueWaitingCheckIn;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * "I'm playing instead of …" at the online venue (docs/features/online-competitions/venue.md §3): which rounds of the
 * original a substitute may take over, and which participant the substitute already is. One rule for the hosts' view (the
 * rounds to tick) and for the answer (AnswerVenueCheckInRequestHandler works them out again under the event's lock, so a
 * round that started or got a result while the host was deciding stays with the original).
 */
readonly final class VenueSubstitution
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineCheckInRequestRepository $requestRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
    ) {
    }

    /**
     * The original's entries that may go to the substitute, by the rounds' start: rounds with online timing whose clock
     * has not started, where the entry holds nothing yet (no online entry, no official data on it or its pair/team) and
     * the substitute ($own, when they are a participant already) is not entered themselves
     *
     * @return list<CompetitionParticipantRound>
     */
    public function remainingEntries(CompetitionParticipant $original, null|CompetitionParticipant $own, DateTimeImmutable $now): array
    {
        $onlineRoundIds = $this->onlineRoundIds($original->competition);
        $ownRoundIds = $own === null ? [] : array_map(
            static fn (CompetitionParticipantRound $entry): string => $entry->round->id->toString(),
            $this->participantRoundRepository->ofParticipant($own->id->toString()),
        );
        $entries = [];

        foreach ($this->participantRoundRepository->ofParticipant($original->id->toString()) as $entry) {
            $roundId = $entry->round->id->toString();
            $clock = RoundClock::fromRound($entry->round, $now);

            if (
                in_array($roundId, $onlineRoundIds, true) === false
                || in_array($roundId, $ownRoundIds, true)
                || $clock->status === RoundClock::RUNNING
                || $clock->hasEnded()
                || $entry->hasOfficialData()
                || ($entry->team !== null && $entry->team->hasOfficialData())
                // A solve recorded in advance as well: it hangs on this very entry
                || $this->onlineEntryRepository->ofEntry($entry->id->toString()) !== null
            ) {
                continue;
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * Whether the original still has a round with online timing that has not ended, besides the entries given away - then
     * their personal link stays as it is
     *
     * @param list<CompetitionParticipantRound> $givenAway
     */
    public function keepsARound(CompetitionParticipant $original, array $givenAway, DateTimeImmutable $now): bool
    {
        $onlineRoundIds = $this->onlineRoundIds($original->competition);
        $givenIds = array_map(static fn (CompetitionParticipantRound $entry): string => $entry->id->toString(), $givenAway);

        foreach ($this->participantRoundRepository->ofParticipant($original->id->toString()) as $entry) {
            if (
                in_array($entry->id->toString(), $givenIds, true) === false
                && in_array($entry->round->id->toString(), $onlineRoundIds, true)
                && RoundClock::fromRound($entry->round, $now)->hasEnded() === false
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The participant the player already is at the event - only a row that is provably theirs
     * (CompetitionParticipant::isProvenToBeThePlayers()): one they merely picked from the list is nobody's proof, so
     * neither its place nor its personal link is handed to them
     */
    public function ownRow(Competition $competition, Player $player): null|CompetitionParticipant
    {
        foreach ($this->getCompetitionParticipants->getPlayerConnections($competition->id->toString(), $player->id->toString()) as $participantId) {
            $participant = $this->participantRepository->get($participantId);
            $this->participantRepository->refresh($participant);

            if ($participant->isDeleted() === false && $participant->isProvenToBeThePlayers()) {
                return $participant;
            }
        }

        return null;
    }

    /**
     * The rounds a host may tick for every "instead of" waiting: check-in id => participant id => rounds, the next first
     *
     * @param list<VenueWaitingCheckIn> $waiting
     * @return array<string, array<string, list<CompetitionRound>>>
     */
    public function roundChoices(Competition $competition, array $waiting, DateTimeImmutable $now): array
    {
        $choices = [];

        foreach ($waiting as $checkIn) {
            if ($checkIn->isSubstitution() === false) {
                continue;
            }

            $player = $this->requestRepository->getOfCompetition($competition->id->toString(), $checkIn->id)->player;
            $own = $player !== null ? $this->ownRow($competition, $player) : null;

            foreach ($checkIn->candidates as $candidate) {
                $choices[$checkIn->id][$candidate->participantId] = array_map(
                    static fn (CompetitionParticipantRound $entry): CompetitionRound => $entry->round,
                    $this->remainingEntries($this->participantRepository->get($candidate->participantId), $own, $now),
                );
            }
        }

        return $choices;
    }

    /**
     * @return list<string>
     */
    private function onlineRoundIds(Competition $competition): array
    {
        return array_map(
            static fn (OnlineRound $onlineRound): string => $onlineRound->round->id->toString(),
            $this->onlineRoundRepository->ofCompetition($competition->id->toString()),
        );
    }
}
