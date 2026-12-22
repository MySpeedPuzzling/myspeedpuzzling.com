<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundHasRegistrations;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundHasResults;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OfficialResultsChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationsChangedMeanwhile;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Query\GetRoundRemovalRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionAdvancementStepRepository;
use SpeedPuzzling\Web\Repository\CompetitionStandingRepository;
use SpeedPuzzling\Web\Exceptions\SecretPuzzlesWouldBeRevealed;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\RoundStopwatchReveal;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DeleteCompetitionRoundHandler
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private Connection $database,
        private SecretPuzzleHides $secretPuzzleHides,
        private SecretRevealPreview $secretRevealPreview,
        private OfficialResultsGuard $officialResultsGuard,
        private RoundStopwatchReveal $roundStopwatchReveal,
        private ClockInterface $clock,
        private CompetitionStandingRepository $standingRepository,
        private CompetitionAdvancementStepRepository $advancementStepRepository,
        private RoundRegistrations $roundRegistrations,
        private GetRoundRemovalRegistrations $getRoundRemovalRegistrations,
        private ParticipantLinks $participantLinks,
    ) {
    }

    /**
     * @throws CompetitionRoundNotFound a round of another event
     * @throws CompetitionRoundHasResults
     * @throws CompetitionRoundHasRegistrations
     * @throws RoundRegistrationsChangedMeanwhile
     * @throws SecretPuzzlesWouldBeRevealed
     * @throws OfficialResultsChangedMeanwhile
     */
    public function __invoke(DeleteCompetitionRound $message): void
    {
        // The event whose lock this message holds (SerializedByLock) - never a round of another one
        if ($this->competitionRoundRepository->get($message->roundId)->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new CompetitionRoundNotFound();
        }

        $params = ['id' => $message->roundId];

        if ($message->refuseWhenItHasResults) {
            $resultsCount = $this->database
                ->executeQuery('SELECT COUNT(*) FROM puzzle_solving_time WHERE competition_round_id = :id', $params)
                ->fetchOne();
            // Official results recorded by the organiser count as results too - a qualified mark as well
            $resultsCount = (is_numeric($resultsCount) ? (int) $resultsCount : 0)
                + $this->officialResultsGuard->countEntriesWithOfficialDataInRound($message->roundId);

            if ($resultsCount > 0) {
                throw new CompetitionRoundHasResults($resultsCount);
            }
        }

        // Read under the event's lock: a payment noted a moment ago is never deleted without a word
        if ($message->refuseWhenItHasResults || $message->confirmedRegistrationsHash !== null) {
            $registrations = $this->competitionRoundRepository->get($message->roundId)->competition->takesRegistrationsByRound()
                ? $this->getRoundRemovalRegistrations->of($message->competitionId, $message->roundId)
                : null;

            if ($message->refuseWhenItHasResults && $registrations !== null) {
                throw new CompetitionRoundHasRegistrations($registrations->places + $registrations->waiting);
            }

            if ($message->confirmedRegistrationsHash !== null && hash_equals($registrations?->hash() ?? '', $message->confirmedRegistrationsHash) === false) {
                throw new RoundRegistrationsChangedMeanwhile();
            }
        }

        // Secret puzzles of the rounds going away - re-synced afterwards from the rounds left, never revealed by accident
        /** @var array<string> $roundIds */
        $roundIds = [$message->roundId];
        // Locks the rounds, then their secret puzzles - waits for every other change of them (SecretPuzzleHides)
        $secretPuzzleIds = $this->secretPuzzleHides->lockRoundsForChange($roundIds);

        // The official results the organiser agreed to lose are still exactly these - checked under the lock
        if ($message->confirmedOfficialResultsHash !== null) {
            $officialResults = $this->officialResultsGuard->entriesWithOfficialData($message->roundId);

            if (hash_equals(OfficialResultsGuard::hashEntries($officialResults), $message->confirmedOfficialResultsHash) === false) {
                throw new OfficialResultsChangedMeanwhile();
            }
        }

        if ($message->refuseToReveal || $message->confirmedRevealHash !== null) {
            $revealed = $this->secretRevealPreview->byRemoving(array_values(
                $this->competitionRoundRepository->get($message->roundId)->roundPuzzles->toArray(),
            ));

            if (SecretRevealPreview::refuses($revealed, $message->refuseToReveal, $message->confirmedRevealHash)) {
                throw new SecretPuzzlesWouldBeRevealed($revealed);
            }
        }

        // A countdown with "Reveal the puzzles" still ahead never reveals at its moment once the round is gone: taken back
        // while its rows exist - without them the puzzles' dates stay as they are (RoundStopwatchReveal)
        if ($secretPuzzleIds !== []) {
            $this->roundStopwatchReveal->withdrawBeforeRemoving(
                $this->competitionRoundRepository->get($message->roundId)->roundPuzzles,
                $this->clock->now(),
            );
        }

        // People who chose the round (registration.md "Per round"): whoever waited only for it has nothing left here
        if ($this->competitionRoundRepository->get($message->roundId)->competition->takesRegistrationsByRound()) {
            foreach ($this->roundRegistrations->roundIsGoing($this->competitionRoundRepository->get($message->roundId), $this->clock->now()) as $participant) {
                $participant->softDelete($this->clock->now());
                $this->participantLinks->participantRemoved($participant, $this->clock->now());
            }
        }

        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET competition_round_id = NULL, round_chosen = false WHERE competition_round_id = :id',
            $params,
        );
        $this->database->executeStatement(
            'DELETE FROM competition_participant_round WHERE round_id = :id',
            $params,
        );
        $this->database->executeStatement(
            'DELETE FROM competition_team WHERE round_id = :id',
            $params,
        );
        $this->database->executeStatement(
            'DELETE FROM competition_round_puzzle WHERE round_id = :id',
            $params,
        );

        $round = $this->competitionRoundRepository->get($message->roundId);

        // The event's standings lose the round (competition toolkit A6) - none for an event without standings
        foreach ($this->standingRepository->ofCompetition($round->competition) as $standing) {
            $standing->pruneRound($message->roundId);
        }

        // ... and its advancement steps (competition toolkit A8): a step left without sources or targets goes too
        foreach ($this->advancementStepRepository->ofCompetition($round->competition) as $step) {
            if ($step->pruneRound($message->roundId) && $step->isEmpty()) {
                $this->advancementStepRepository->delete($step);
            }
        }

        // Its competition's times - and an edition's series picks - are reconciled once it is gone (CompetitionRoundsChanged)
        $round->recordRemoval();
        $this->competitionRoundRepository->delete($round);

        $this->secretPuzzleHides->resyncByIds($secretPuzzleIds);
    }
}
