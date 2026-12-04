<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use InvalidArgumentException;

/**
 * The settings of a `sum` standing (A-round-formats.md §3.3): an unfinished round scores the time limit plus
 * `penaltySecondsPerPiece` per missing piece; `order` orders the complete entrants; `missing` decides what a round
 * without a score does. `penaliseFinishedMissing` (competition toolkit T6, default off): the same penalty also for the
 * pieces a finished puzzle lacked (a piece missing from the factory) - off, they are shown and counted, never timed.
 * `countBest` (leagues J10, standings.md "Count the best N"): only the best N round scores of an entrant count (CountBest),
 * null = every round (every standing before); `dropTiming` says when the rest is dropped (StandingDropTiming).
 */
final readonly class StandingRules
{
    public const int PENALTY_MAX = 600;
    public const int COUNT_BEST_MAX = 50;

    public function __construct(
        public int $penaltySecondsPerPiece = 0,
        public StandingOrder $order = StandingOrder::FinishedRoundsFirst,
        public StandingMissing $missing = StandingMissing::Incomplete,
        public bool $penaliseFinishedMissing = false,
        public null|int $countBest = null,
        // When the best N drop the rest (leagues J14) - only meaningful with countBest
        public StandingDropTiming $dropTiming = StandingDropTiming::AtEnd,
    ) {
        if ($penaltySecondsPerPiece < 0 || $penaltySecondsPerPiece > self::PENALTY_MAX) {
            throw new InvalidArgumentException(sprintf('The penalty per missing piece is 0..%d seconds.', self::PENALTY_MAX));
        }

        if ($countBest !== null && ($countBest < 1 || $countBest > self::COUNT_BEST_MAX)) {
            throw new InvalidArgumentException(sprintf('Count the best 1..%d rounds.', self::COUNT_BEST_MAX));
        }
    }

    /**
     * `countBest` + `dropTiming` only when countBest is set - every other standing's JSON stays as it was.
     *
     * @return array{penaltySecondsPerPiece: int, order: string, missing: string, penaliseFinishedMissing: bool, countBest?: int, dropTiming?: string}
     */
    public function toArray(): array
    {
        $array = [
            'penaltySecondsPerPiece' => $this->penaltySecondsPerPiece,
            'order' => $this->order->value,
            'missing' => $this->missing->value,
            'penaliseFinishedMissing' => $this->penaliseFinishedMissing,
        ];

        if ($this->countBest !== null) {
            $array['countBest'] = $this->countBest;
            $array['dropTiming'] = $this->dropTiming->value;
        }

        return $array;
    }
}
