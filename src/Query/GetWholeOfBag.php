<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BagQuestions;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * The big puzzle a small one may be a bag of: all of a confirmed box as one picture, or together with it on a card that
 * waits for a moderator. Whether it is a bag at all, BagQuestions says.
 */
readonly final class GetWholeOfBag
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function of(string $puzzleId): null|string
    {
        $notSecret = PuzzleSecrecy::sqlNotSecret('whole');
        $wholeId = $this->database->fetchOne(<<<SQL
SELECT whole.id
FROM puzzle whole
WHERE whole.id IN (
        SELECT as_one.puzzle_id
        FROM puzzle_box_item mine
        INNER JOIN puzzle_box_item as_one ON as_one.puzzle_box_id = mine.puzzle_box_id AND as_one.whole_as_one = true
        WHERE mine.puzzle_id = :puzzleId AND mine.whole_as_one = false
        UNION
        SELECT member.id::uuid
        FROM puzzle_box_suggestion suggestion
        CROSS JOIN LATERAL jsonb_array_elements_text(suggestion.puzzle_ids) AS member(id)
        WHERE suggestion.status = :pending AND suggestion.puzzle_ids @> to_jsonb(ARRAY[:puzzleId::text])
    )
    AND whole.pieces_count >= :pieces
    AND {$notSecret}
ORDER BY whole.pieces_count DESC, whole.id
LIMIT 1
SQL, [
            'puzzleId' => strtolower($puzzleId),
            'pending' => PuzzleBoxSuggestionStatus::Pending->value,
            'pieces' => BagQuestions::MIN_PIECES_OF_WHOLE,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return is_string($wholeId) ? $wholeId : null;
    }
}
