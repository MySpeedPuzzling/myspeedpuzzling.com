<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountBest;
use SpeedPuzzling\Web\Value\StandingMissing;
use SpeedPuzzling\Web\Value\StandingScoreStatus;

/**
 * A computed standing (GetStandingResults): its rounds as columns and its entrants in order.
 */
readonly final class StandingTable
{
    /**
     * @param list<StandingRoundColumn> $rounds the standing's rounds that are rounds of its event and category, in its order
     * @param list<StandingRow> $rows
     * @param null|list<StandingStage> $stages a `stages` standing's stages (competition toolkit v2 S5) - empty when its
     *     category has no bracket (no valid advancement step, or steps clashing); null for a `sum` standing
     */
    public function __construct(
        public CompetitionStandingOverview $standing,
        public array $rounds,
        public array $rows,
        // Rounds of the stored list that are not rounds of the event and category any more (a category changed) - skipped
        public int $skippedRounds,
        // The organiser's view: computed over every round, published or not
        public bool $includesUnpublished,
        public null|array $stages = null,
    ) {
    }

    /**
     * A `stages` standing whose category has no bracket: the steps are missing or clash - nobody is classified.
     */
    public function stagesClash(): bool
    {
        return $this->stages === [];
    }

    /**
     * `stages`: how many stages place anybody yet (public: all their rounds published)
     */
    public function stagesClassified(): int
    {
        return count(array_filter($this->stages ?? [], static fn (StandingStage $stage): bool => $stage->classified));
    }

    public function stagesTotal(): int
    {
        return count($this->stages ?? []);
    }

    public function stage(int $number): null|StandingStage
    {
        return array_find($this->stages ?? [], static fn (StandingStage $stage): bool => $stage->number === $number);
    }

    public function roundsCounted(): int
    {
        return count(array_filter($this->rounds, static fn (StandingRoundColumn $round): bool => $round->counted));
    }

    public function roundsTotal(): int
    {
        return count($this->rounds);
    }

    /**
     * How many scores make an entrant complete: the rounds counted so far - with count the best N, CountBest::required()
     * (the badge "1 of 2")
     */
    public function roundsRequired(): int
    {
        $countBest = $this->standing->rules->countBest;

        return $countBest !== null ? CountBest::required($countBest, $this->roundsCounted(), $this->roundsTotal(), $this->standing->rules->dropTiming) : $this->roundsCounted();
    }

    /**
     * Count the best N: some score is not among an entrant's best - the legend explains the struck-through times
     */
    public function hasDroppedScores(): bool
    {
        return array_any($this->rows, static fn (StandingRow $row): bool => array_any($row->perRound, static fn (StandingRoundScore $score): bool => $score->dropped));
    }

    /**
     * Not final yet: a round does not count yet, or (organiser's view) a round's results are not published.
     */
    public function isProvisional(): bool
    {
        if ($this->stagesClash()) {
            return true;
        }

        foreach ($this->rounds as $round) {
            if ($round->counted === false || ($this->includesUnpublished && $round->published === false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<StandingRoundColumn> rounds without a time limit where somebody did not finish - those results cannot
     *     score
     */
    public function roundsWithoutLimit(): array
    {
        return array_values(array_filter($this->rounds, static fn (StandingRoundColumn $round): bool => $round->hasUnfinished && $round->minutesLimit === null));
    }

    /**
     * @return list<StandingRoundColumn> rounds where somebody did not finish, whose pieces are unknown, while a penalty per
     *     missing piece is set
     */
    public function roundsWithoutPieces(): array
    {
        if ($this->standing->rules->penaltySecondsPerPiece === 0) {
            return [];
        }

        return array_values(array_filter($this->rounds, static fn (StandingRoundColumn $round): bool => $round->hasUnfinished && $round->piecesUnknown));
    }

    /**
     * as_zero_pieces (world-series-rules.md W1-a): the pair/team line-ups missing from some counted round - a substitute
     * makes another line-up, and each of the two would be scored a no-show where the other one played. 0 with any other
     * rule.
     */
    public function lineupsInSomeRounds(): int
    {
        if ($this->standing->rules->missing !== StandingMissing::AsZeroPieces) {
            return 0;
        }

        return count(array_filter($this->rows, static fn (StandingRow $row): bool => str_starts_with($row->key, 'l:') && array_any(
            $row->perRound,
            static fn (StandingRoundScore $score): bool => $score->result === null
                && ($score->status === StandingScoreStatus::NotInRound || $score->status === StandingScoreStatus::NoShow),
        )));
    }

    /**
     * as_zero_pieces in the organiser's preview: a round counts already but is not published - entrants without a result
     * there are no no-shows yet (they may still be solving), they become ones once it is published.
     */
    public function noShowsWaitForPublishing(): bool
    {
        return $this->standing->rules->missing === StandingMissing::AsZeroPieces
            && $this->includesUnpublished
            && array_any($this->rounds, static fn (StandingRoundColumn $round): bool => $round->counted && $round->published === false);
    }

    /**
     * The organiser JSON (official_results_standing_state, A-round-formats.md §6.4).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'standing' => [
                ...$this->standing->toArray(),
                'provisional' => $this->isProvisional(),
                'includesUnpublished' => $this->includesUnpublished,
                'roundsCounted' => $this->roundsCounted(),
                'roundsTotal' => $this->roundsTotal(),
                // Count the best N: the scores each entrant needs now - only on such a standing
                ...($this->standing->rules->countBest !== null ? ['roundsRequired' => $this->roundsRequired()] : []),
            ],
            'rounds' => array_map(static fn (StandingRoundColumn $round): array => $round->toArray(), $this->rounds),
            'rows' => array_map(static fn (StandingRow $row): array => $row->toArray(), $this->rows),
            // `stages` only - a `sum` standing's JSON stays as it was
            ...($this->stages !== null ? ['stages' => array_map(static fn (StandingStage $stage): array => $stage->toArray(), $this->stages)] : []),
        ];
    }
}
