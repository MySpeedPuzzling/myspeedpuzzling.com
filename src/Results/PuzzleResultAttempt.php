<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\GeneratedRoundName;

/**
 * One attempt of the subject (a player, or one exact pair/team) on a puzzle - a row of the result detail.
 */
readonly final class PuzzleResultAttempt
{
    public function __construct(
        public string $timeId,
        // Whoever tracked the time
        // Null for an imported event result nobody has claimed yet (docs/features/event-results-import/README.md)
        public null|string $trackedByPlayerId,
        // NULL = relax solve
        public null|int $time,
        public null|DateTimeImmutable $finishedAt,
        public DateTimeImmutable $trackedAt,
        public bool $firstAttempt,
        public bool $unboxed,
        public bool $suspicious,
        public null|string $comment,
        public null|string $finishedPuzzlePhoto,
        public null|string $competitionId,
        public null|string $competitionShortcut,
        public null|string $competitionName,
        public null|string $competitionSlug,
        public null|string $competitionSeriesName,
        public null|string $competitionSeriesShortcut,
        public null|string $competitionSeriesSlug,
        /**
         * Registered members of the pair/team (empty for a solo attempt) - every one of them may edit it
         *
         * @var list<string>
         */
        public array $memberPlayerIds = [],
        public bool $isBest = false,
        // Change against the timed attempt before it: negative = faster. Null on a time that waits for verification, which
        // is also skipped when the next one looks for the attempt before it
        public null|int $deltaToPrevious = null,
        // An imported event result (docs/features/event-results-import/README.md "Gates"): the event's - nobody edits or
        // deletes it, its claimers release their spot instead
        public bool $importedFromEvent = false,
        // How exactly the solve day is known (date-precision.md): a day, or only its month or year
        public DatePrecision $datePrecision = DatePrecision::Day,
        // An unfinished result (docs/features/competitions-management/unfinished-results-plan.md): the pieces placed
        // when the round's time ran out - $time is then null, and it is no relax solve
        public null|int $piecesPlaced = null,
        // Its total when they finished it afterwards - display only
        public null|int $finishedLaterSeconds = null,
        // The event a "Link my results" link waits for (not public yet - creation-wizard.md "Backfill") - set only for a
        // viewer who may change the time (GetPuzzleResultDetail), null for everybody else
        public null|string $waitingEventName = null,
        /**
         * "Choose the round" (shared-puzzles-and-divisions.md §2.4 row 16): the rounds of its event that hold its puzzle
         * in its solo/pair/team category, when there are several and the player has not chosen one (`current` = the
         * round the rule linked it to, if any) - set only for a viewer who may change the time (GetPuzzleResultDetail),
         * empty for everybody else
         *
         * @var list<array{id: string, name: string, generatedName: null|GeneratedRoundName, current: bool}>
         */
        public array $roundChoices = [],
        // An unfinished result's time limit (UnfinishedPace) - null on every other attempt
        public null|int $timeLimitSeconds = null,
        /**
         * Photos 2-5, in order (docs/features/result-photos.md) - set only for a viewer who may change the time
         * (GetPuzzleResultDetail), empty for everybody else
         *
         * @var list<string>
         */
        public array $extraPhotos = [],
        // Kept going into the round's extra time: the seconds the pieces were placed in (placedInSeconds())
        public null|int $keptGoingSeconds = null,
        // How far behind the best attempt this time is. Null on the best one, on a time that waits for verification and
        // where $deltaToPrevious says the same number
        public null|int $behindBest = null,
        // The official result of its round, solved offline: recorded with a camera before the round and checked by a host
        // (docs/features/online-competitions/venue-parts.md §7)
        public bool $solvedOffline = false,
    ) {
    }

    /**
     * The round the rule linked the time to, when the player may still choose another
     *
     * @return null|array{id: string, name: string, generatedName: null|GeneratedRoundName, current: bool}
     */
    public function currentRoundChoice(): null|array
    {
        return array_find($this->roundChoices, static fn (array $choice): bool => $choice['current']);
    }

    public function isUnfinished(): bool
    {
        return $this->piecesPlaced !== null;
    }

    /**
     * The seconds an unfinished result's pieces were placed in - its PPM and estimated finish: how long it kept going into
     * the extra time (docs/features/online-competitions/extra-time.md), else its time limit
     */
    public function placedInSeconds(): null|int
    {
        return $this->keptGoingSeconds ?? $this->timeLimitSeconds;
    }

    public function isEditableBy(null|string $playerId): bool
    {
        if ($playerId === null || $this->importedFromEvent) {
            return false;
        }

        return $playerId === $this->trackedByPlayerId || in_array($playerId, $this->memberPlayerIds, true);
    }

    public function withComparison(bool $isBest, null|int $deltaToPrevious, null|int $behindBest = null): self
    {
        return new self(
            timeId: $this->timeId,
            trackedByPlayerId: $this->trackedByPlayerId,
            time: $this->time,
            finishedAt: $this->finishedAt,
            trackedAt: $this->trackedAt,
            firstAttempt: $this->firstAttempt,
            unboxed: $this->unboxed,
            suspicious: $this->suspicious,
            comment: $this->comment,
            finishedPuzzlePhoto: $this->finishedPuzzlePhoto,
            competitionId: $this->competitionId,
            competitionShortcut: $this->competitionShortcut,
            competitionName: $this->competitionName,
            competitionSlug: $this->competitionSlug,
            competitionSeriesName: $this->competitionSeriesName,
            competitionSeriesShortcut: $this->competitionSeriesShortcut,
            competitionSeriesSlug: $this->competitionSeriesSlug,
            memberPlayerIds: $this->memberPlayerIds,
            isBest: $isBest,
            deltaToPrevious: $deltaToPrevious,
            importedFromEvent: $this->importedFromEvent,
            datePrecision: $this->datePrecision,
            piecesPlaced: $this->piecesPlaced,
            finishedLaterSeconds: $this->finishedLaterSeconds,
            waitingEventName: $this->waitingEventName,
            roundChoices: $this->roundChoices,
            timeLimitSeconds: $this->timeLimitSeconds,
            extraPhotos: $this->extraPhotos,
            keptGoingSeconds: $this->keptGoingSeconds,
            behindBest: $behindBest,
            solvedOffline: $this->solvedOffline,
        );
    }
}
