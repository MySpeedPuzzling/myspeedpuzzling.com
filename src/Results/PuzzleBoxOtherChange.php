<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * What another waiting suggestion says about the same box, beside the reviewed one (PuzzleBoxChangeReview). The moderators'
 * pages are English.
 */
readonly final class PuzzleBoxOtherChange
{
    /**
     * @param list<string> $names
     * @param list<string> $lines All of it in short
     */
    public function __construct(
        public string $id,
        public DateTimeImmutable $submittedAt,
        public string $who,
        public array $names,
        public null|int $puzzlesCount,
        public array $lines,
    ) {
    }
}
