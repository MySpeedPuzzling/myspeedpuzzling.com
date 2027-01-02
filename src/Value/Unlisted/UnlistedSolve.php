<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Unlisted;

use DateTimeImmutable;
use InvalidArgumentException;
use SpeedPuzzling\Web\Value\DataImport\ImportedResult;

/**
 * A solve the player types by hand on a puzzle only they see (docs/features/data-import/unlisted-puzzles.md "A solve by
 * hand"): with a time or relaxed without one, on a day or without a date. Pair and team come from how many people are named.
 *
 * It takes nothing the import's writer would refuse once the puzzle is matched, as far as that can be known before.
 */
readonly final class UnlistedSolve
{
    public const int COMMENT_MAX_LENGTH = 500;
    /** What the add form's picker allows */
    public const int MAX_PEOPLE = 15;
    public const int NAME_MAX_LENGTH = 100;

    /**
     * @param null|int $seconds null: relaxed, without a time
     * @param null|string $day Y-m-d, null: no date
     * @param list<string> $people the other people's names. Nobody of them is told or sees it
     */
    public function __construct(
        public null|int $seconds = null,
        public null|string $day = null,
        public array $people = [],
        public bool $firstTry = false,
        public null|string $comment = null,
    ) {
        if ($seconds !== null && ($seconds <= 0 || $seconds > ImportedResult::MAX_SECONDS)) {
            throw new InvalidArgumentException('A solve has a time from one second to 999:59:59, or none.');
        }

        $date = $day === null ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        if ($date === false || $date?->format('Y-m-d') !== $day) {
            throw new InvalidArgumentException('A solve has a day (Y-m-d), or none.');
        }

        if ($comment !== null && mb_strlen($comment) > self::COMMENT_MAX_LENGTH) {
            throw new InvalidArgumentException('The comment of a solve is too long.');
        }

        if (count($people) > self::MAX_PEOPLE) {
            throw new InvalidArgumentException('A solve names too many people.');
        }
    }
}
