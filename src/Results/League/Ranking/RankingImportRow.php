<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Value\League\Ranking\RankingImportField;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;

/**
 * One row of an organiser's list as it was read: the line of points, or what is wrong with it (a row with a problem is left
 * out of the import, never guessed).
 */
readonly final class RankingImportRow
{
    /**
     * @param int $number as the organiser sees it in the file
     * @param array<string, string> $problems field => what the file says there
     * @param array<string, string> $ignored field => a value that could not be used, though the line counts without it
     */
    public function __construct(
        public int $number,
        public null|RankingImportedLine $line,
        public array $problems = [],
        public array $ignored = [],
    ) {
    }

    /**
     * @param array<string, string> $values field => text
     */
    public static function refused(int $number, array $values, RankingImportField ...$fields): self
    {
        $problems = [];

        foreach ($fields as $field) {
            $problems[$field->value] = $values[$field->value] ?? '';
        }

        return new self($number, null, $problems);
    }
}
