<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\TooManyPuzzlesSelected;
use Symfony\Component\HttpFoundation\Request;

/**
 * The puzzles a player selected on one of their own list pages - a collection, the wishlist, sell/swap, unsolved or
 * lend/borrow (docs/features/collections/bulk-actions.md). Read from the POST body, never the URL: a list may hold
 * thousands of puzzles. All ids travel in one field (`puzzles`, comma separated) - PHP reads the first 1,000 fields of a
 * form (`max_input_vars`) and drops the rest without a word.
 */
readonly final class PuzzleSelection
{
    public const string CSRF_TOKEN_ID = 'collection_selection';

    public const string FIELD = 'puzzles';

    // One request changes at most so many - more is refused before anything is changed, never cut
    public const int MAX_PUZZLES = 5000;

    // The same for an action that works puzzle by puzzle, each with an event of its own (copy, lend, sold...): every further
    // one takes longer than the last, 250 take seconds and 500 half a minute (bulk-actions.md "How long it takes")
    public const int MAX_ONE_BY_ONE = 250;

    // A page opened before the ids went into one field sends `puzzleIds[]`: more than this may have lost some on the way
    private const string FIELD_PER_PUZZLE = 'puzzleIds';
    private const int MAX_FIELDS = 900;

    /**
     * @param list<string> $puzzleIds
     */
    private function __construct(
        public array $puzzleIds,
    ) {
    }

    /**
     * @throws TooManyPuzzlesSelected
     */
    public static function fromRequest(Request $request, int $max = self::MAX_PUZZLES): self
    {
        $perPuzzle = $request->request->all(self::FIELD_PER_PUZZLE);

        if (count($perPuzzle) > self::MAX_FIELDS) {
            throw new TooManyPuzzlesSelected(self::MAX_FIELDS);
        }

        $puzzleIds = [];

        foreach ([...explode(',', $request->request->getString(self::FIELD)), ...$perPuzzle] as $puzzleId) {
            if (is_string($puzzleId) && Uuid::isValid($puzzleId)) {
                $puzzleIds[strtolower($puzzleId)] = true;
            }
        }

        if (count($puzzleIds) > $max) {
            throw new TooManyPuzzlesSelected($max);
        }

        return new self(array_keys($puzzleIds));
    }
}
