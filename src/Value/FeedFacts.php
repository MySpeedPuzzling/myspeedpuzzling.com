<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a finish meant at the moment it was logged, computed once by FeedFactsCalculator and stored in
 * `feed_event.facts` (docs/features/home-feed/phase-2-feed.md "Facts"). Never names, never another player's id.
 */
readonly final class FeedFacts
{
    public const array BRAND_MILESTONES = [10, 25, 50, 100, 250, 500];

    public function __construct(
        // The time's place among the puzzle's best times of the same kind (solo / pair / team), timed results only
        public null|int $rank = null,
        public null|int $of = null,
        public bool $puzzleRecord = false,
        // The record it beat (the actor's own earlier one included) - only with $puzzleRecord, written since 2026-12-23
        public null|int $recordPrevious = null,
        // Personal best on the piece count: the solo time it beat
        public null|int $pbPrevious = null,
        // Beat the actor's own earlier solo time on this puzzle
        public null|int $ownBestPrevious = null,
        // The actor's previous solo best on the puzzle - for the overtake rule of "Beat your time"
        public null|int $prevBestSeconds = null,
        public bool $firstTry = false,
        public bool $unboxed = false,
        public bool $relax = false,
        // n-th result of the actor, set only at a milestone (PlayerMomentType::PUZZLE_MILESTONES)
        public null|int $nthResult = null,
        // Pieces placed milestone crossed (PlayerMomentType::PIECES_MILESTONES)
        public null|int $piecesMilestone = null,
        // n-th result of the actor with this brand, set only at FeedFacts::BRAND_MILESTONES
        public null|int $nthOfBrand = null,
        // The first finish ever of a piece count of 1000+
        public null|int $firstOfPieces = null,
        // Round results: how many results were published
        public null|int $resultsCount = null,
        // The actor's first result ever (a new puzzler) - written since 2026-12-09, older rows never carry it
        public bool $firstResult = false,
    ) {
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $key): null|int => isset($data[$key]) && is_numeric($data[$key]) ? (int) $data[$key] : null;
        $bool = static fn (string $key): bool => ($data[$key] ?? false) === true;

        return new self(
            rank: $int('rank'),
            of: $int('of'),
            puzzleRecord: $bool('puzzle_record'),
            recordPrevious: $int('record_previous'),
            pbPrevious: $int('pb_previous'),
            ownBestPrevious: $int('own_best_previous'),
            prevBestSeconds: $int('prev_best_seconds'),
            firstTry: $bool('first_try'),
            unboxed: $bool('unboxed'),
            relax: $bool('relax'),
            nthResult: $int('nth_result'),
            piecesMilestone: $int('pieces_milestone'),
            nthOfBrand: $int('nth_of_brand'),
            firstOfPieces: $int('first_of_pieces'),
            resultsCount: $int('results_count'),
            firstResult: $bool('first_result'),
        );
    }

    /**
     * @return array<string, int|bool>
     */
    public function toArray(): array
    {
        return array_filter([
            'rank' => $this->rank,
            'of' => $this->of,
            'puzzle_record' => $this->puzzleRecord,
            'record_previous' => $this->recordPrevious,
            'pb_previous' => $this->pbPrevious,
            'own_best_previous' => $this->ownBestPrevious,
            'prev_best_seconds' => $this->prevBestSeconds,
            'first_try' => $this->firstTry,
            'unboxed' => $this->unboxed,
            'relax' => $this->relax,
            'nth_result' => $this->nthResult,
            'pieces_milestone' => $this->piecesMilestone,
            'nth_of_brand' => $this->nthOfBrand,
            'first_of_pieces' => $this->firstOfPieces,
            'results_count' => $this->resultsCount,
            'first_result' => $this->firstResult,
        ], static fn (null|int|bool $value): bool => $value !== null && $value !== false);
    }

    public function isMilestone(): bool
    {
        return $this->nthResult !== null || $this->piecesMilestone !== null;
    }

    /**
     * A record-type fact: what the Records chip and the Records switch are about
     */
    public function isRecordType(): bool
    {
        return $this->puzzleRecord
            || ($this->rank !== null && $this->rank <= 3 && ($this->of ?? 0) >= FeedWeight::MIN_SOLVERS_TOP3)
            || $this->pbPrevious !== null
            || $this->ownBestPrevious !== null;
    }
}
