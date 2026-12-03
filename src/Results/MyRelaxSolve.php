<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PuzzlingType;

/**
 * One of the viewer's own relax solves (no time) of a puzzle - a row of "My attempts" on the puzzle page, never part of
 * the leaderboard, the best time, a new PB or the chart (GetMyRelaxSolves)
 */
readonly final class MyRelaxSolve
{
    public function __construct(
        public string $timeId,
        public PuzzlingType $puzzlingType,
        public null|DateTimeImmutable $finishedAt,
        public DatePrecision $datePrecision,
        public DateTimeImmutable $trackedAt,
        // Same rule as PuzzleSolver / PuzzleSolversGroup::isEditableBy(): the viewer's own row, never an imported event result
        public bool $editable,
    ) {
    }

    /**
     * @param array{
     *     time_id: string,
     *     puzzling_type: string,
     *     finished_at: null|string,
     *     finished_at_precision: null|string,
     *     tracked_at: string,
     *     editable: bool|int|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            timeId: $row['time_id'],
            puzzlingType: PuzzlingType::from($row['puzzling_type']),
            finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
            datePrecision: DatePrecision::ofStored($row['finished_at_precision']),
            trackedAt: new DateTimeImmutable($row['tracked_at']),
            editable: $row['editable'] === true || $row['editable'] === 1 || $row['editable'] === '1' || $row['editable'] === 't',
        );
    }
}
