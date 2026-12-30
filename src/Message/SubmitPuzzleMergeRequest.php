<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

readonly final class SubmitPuzzleMergeRequest
{
    /**
     * @param array<string> $duplicatePuzzleIds
     * @param array<string, string> $reportedNameLanguages Optional: puzzle id => the language its name is in, as the
     *                                                     reporter says ("this record is the Czech box")
     * @param null|string $scannedEan The barcode scanned for the source puzzle and found on the other one ("Is it the same
     *                                puzzle?") - null = reported any other way
     * @param bool $evenIfReported Filed although a report of exactly these puzzles waits (the internal API)
     */
    public function __construct(
        public string $mergeRequestId,
        public string $sourcePuzzleId,
        public string $reporterId,
        public array $duplicatePuzzleIds,
        public array $reportedNameLanguages = [],
        public bool $evenIfReported = false,
        public null|string $scannedEan = null,
    ) {
    }
}
