<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Closure;
use SpeedPuzzling\Web\Value\FallbackPuzzleSearch;
use SpeedPuzzling\Web\Value\PuzzleWordsInAnyOrder;
use SpeedPuzzling\Web\Value\SearchRepair;
use SpeedPuzzling\Web\Value\SearchTypingMistakes;

/**
 * What a puzzle search that found nothing tries next (docs/features/site-search.md, "Nothing found as typed"): the same
 * words in any order (PuzzleWordsInAnyOrder), then the text with its typing mistakes repaired (SearchTypingMistakes).
 * Never both at once. At most two reads, and one alone for a text without a typing mistake. Each has a time limit, 100 ms
 * together: one that is stopped means "nothing found", as if there were no fallback.
 *
 * For the site search and the puzzle database only, called after an empty answer: pickers, scanners, imports and the API
 * answer what was asked. The caller counts with its own filters and the search's own rules, so a repair never leads to
 * a puzzle the search itself would not show.
 */
readonly final class PuzzleSearchFallback
{
    private const int ANY_ORDER_MILLISECONDS = 30;
    private const int REPAIR_MILLISECONDS = 70;

    public function __construct(
        private SearchWords $searchWords,
        private TimeLimitedQueries $timeLimitedQueries,
    ) {
    }

    /**
     * @param Closure(non-empty-list<string>, bool): list<int> $countEach how many puzzles each of the texts finds; true = its
     *     words in any order (SearchPuzzle::countEach())
     */
    public function find(string $typed, Closure $countEach): null|FallbackPuzzleSearch
    {
        // A player's code
        if (str_contains($typed, '#')) {
            return null;
        }

        if (PuzzleWordsInAnyOrder::fromUserInput($typed) !== null) {
            $counts = $this->timeLimitedQueries->read(static fn (): array => $countEach([$typed], true), self::ANY_ORDER_MILLISECONDS);

            if ($counts === null) {
                return null;
            }

            $count = $counts[0] ?? 0;

            if ($count > 0) {
                return FallbackPuzzleSearch::inAnyOrder($typed, $count);
            }
        }

        $words = $this->searchWords->list();
        $repairs = $words !== null ? SearchTypingMistakes::repairs($typed, $words) : [];

        if ($repairs === []) {
            return null;
        }

        $texts = array_map(static fn (SearchRepair $repair): string => $repair->text, $repairs);
        $counts = $this->timeLimitedQueries->read(static fn (): array => $countEach($texts, false), self::REPAIR_MILLISECONDS) ?? [];
        $best = SearchTypingMistakes::best($repairs, $counts);

        return $best !== null ? FallbackPuzzleSearch::corrected($repairs[$best]->text, $counts[$best]) : null;
    }
}
