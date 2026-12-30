<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Recap;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPuzzlesNeedingImprovement;
use SpeedPuzzling\Web\Results\PuzzleImprovementHint;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * "The barcode is missing. Got the box? Scan it" after a saved result (docs/features/puzzles-needing-improvement.md "After a
 * saved result"): asked only while the box is still at hand, of whoever saved the result. Everything the result itself
 * tells is checked first, so any other result costs no statement.
 */
readonly final class RecapBarcodeHint
{
    private const int BOX_AT_HAND_DAYS = 2;

    public function __construct(
        private GetPuzzlesNeedingImprovement $getPuzzlesNeedingImprovement,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param bool $boxAsksForNext the page asks for the next puzzle of the box already - one question at a time
     */
    public function forResult(SolvedPuzzleDetail $result, null|string $viewerId, bool $boxAsksForNext): null|PuzzleImprovementHint
    {
        if (
            $boxAsksForNext
            || $viewerId !== $result->playerId
            || $result->importedFromEvent
            || $result->puzzleImageHidden
            || $this->isBoxAtHand($result) === false
            || $this->getPuzzlesNeedingImprovement->missesBarcode($result->puzzleId) === false
        ) {
            return null;
        }

        return new PuzzleImprovementHint(eanMissing: true, imageNeedsImprovement: false, wrongPicture: false);
    }

    private function isBoxAtHand(SolvedPuzzleDetail $result): bool
    {
        if ($result->finishedAt === null || $result->trackedAt === null || $result->datePrecision !== DatePrecision::Day) {
            return false;
        }

        // The finish is a day, often without a time: days are counted, not hours
        return $result->finishedAt >= self::daysBefore($result->trackedAt)->setTime(0, 0)
            && $result->trackedAt >= self::daysBefore($this->clock->now());
    }

    private static function daysBefore(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->modify(sprintf('-%d days', self::BOX_AT_HAND_DAYS));
    }
}
