<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One true, good fact about the result (RecapGoodNewsPicker)
 */
final readonly class RecapGoodNews
{
    /**
     * @param array<string, int|string> $params
     */
    public function __construct(
        public string $key,
        public array $params = [],
    ) {
    }

    /**
     * Whether the result page shows the same in a picture of its own: the player's tries, the puzzle's board or the month
     * (docs/features/result-page.md "Every fact once")
     */
    public function isToldBelow(bool $showsTries, bool $showsBoard): bool
    {
        return match (substr($this->key, (int) strrpos($this->key, '.') + 1)) {
            'personal_best', 'previous_best', 'faster_than_last', 'faster_than_last_unboxed', 'faster_than_last_and_first', 'faster_than_last_unboxed_and_first', 'faster_than_first' => $showsTries,
            'among_first', 'faster_than_most' => $showsBoard,
            'this_month', 'one_more' => true,
            default => false,
        };
    }
}
