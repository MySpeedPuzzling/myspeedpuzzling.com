<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RoundResultChange;

/**
 * The one write path of official results (docs/features/competitions-management/official-results.md): results,
 * table numbers and qualified marks of a round's entries, plus entrants typed in at the venue. Every change is checked
 * three-way against the value the device last saw; the handler answers with one outcome per change
 * (RecordedRoundResults, from the HandledStamp). A dry run checks and answers without writing.
 *
 * `competitionId` is the competition the caller authorised (CompetitionEditVoter, or CompetitionResultsEntryVoter
 * with `resultsOnly`) - a round of another one is refused.
 * Serialised with every other participant write of the event (the participant import, registrations, ...).
 */
readonly final class RecordRoundResults implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $actingPlayerId,
        /** @var list<RoundResultChange> */
        public array $changes,
        public bool $dryRun = false,
        // The acting player is a referee, not an organiser: only `result` changes go through, others are refused
        // (reason `results_only`) - docs/features/competitions-management/live-results.md "Referees"
        public bool $resultsOnly = false,
        // The result was recorded by online timing itself (the automatic confirmation, OnlineAutoConfirmation): the
        // acting player only authorises the write - the entry's "entered by" stays empty (the puzzler's own tap, shown
        // as "Automatic (online)" - OnlineAutomaticResult), never the organiser who turned online timing on
        public bool $enteredAutomatically = false,
        // A league's manager (docs/features/leagues/managers.md) puts into the round only people entered in one of these
        // rounds - the event's nights of their league, as GetLiveResultsEventPeople lists them. Null = anybody of the event
        /** @var null|list<string> */
        public null|array $onlyPeopleOfRoundIds = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
