<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\SearchText;
use SpeedPuzzling\Web\Value\SearchWordList;

/**
 * Every word a puzzle, brand or artist is found by, with the number of puzzles holding it (docs/features/site-search.md,
 * "Typing mistakes"). Reads the whole catalogue - only for SearchWords, which keeps the list; never on a request.
 *
 * Approved puzzles only, and none that is hidden or whose picture is (PuzzleArtists::sqlHidden(): a hidden picture hides
 * the box too): a repair must never offer a word that only a secret puzzle holds. A brand or an artist counts by such
 * puzzles as well, so one known from a secret puzzle alone is missing.
 */
readonly final class GetSearchWords
{
    private const int MIN_LETTERS = 3;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function all(): SearchWordList
    {
        $visible = 'puzzle.approved = true AND NOT ' . PuzzleArtists::sqlHidden('puzzle');
        $parameters = ['now' => $this->clock->now()->format('Y-m-d H:i:s')];
        $minLetters = self::MIN_LETTERS;

        // The keys are folded already (SearchText::fold()). DISTINCT: a word in several names of a puzzle is one puzzle
        $rows = $this->database->executeQuery(<<<SQL
SELECT words.word, SUM(texts.puzzles) AS puzzles
FROM (
    SELECT COALESCE(puzzle.search_names, '') || COALESCE(puzzle.search_names_loose, '') AS body, 1 AS puzzles
    FROM puzzle
    WHERE {$visible}
    UNION ALL
    SELECT artist.name_key || ' ' || artist.other_name_keys, COUNT(*)
    FROM artist
    INNER JOIN puzzle_artist ON puzzle_artist.artist_id = artist.id
    INNER JOIN puzzle ON puzzle.id = puzzle_artist.puzzle_id
    WHERE {$visible}
    GROUP BY artist.id
) texts
CROSS JOIN LATERAL (
    SELECT DISTINCT word
    FROM regexp_split_to_table(texts.body, '[^[:alnum:]]+') AS word
    WHERE word ~ '^[a-z]{{$minLetters},}$'
) words
GROUP BY words.word
SQL, $parameters)->fetchAllKeyValue();

        $puzzles = [];

        foreach ($rows as $word => $count) {
            $puzzles[(string) $word] = is_numeric($count) ? (int) $count : 0;
        }

        // Brands have no folded key, and Postgres does not fold for the search
        $brands = $this->database->executeQuery(<<<SQL
SELECT manufacturer.name, COUNT(*) AS puzzles
FROM manufacturer
INNER JOIN puzzle ON puzzle.manufacturer_id = manufacturer.id
WHERE manufacturer.approved = true AND {$visible}
GROUP BY manufacturer.id
SQL, $parameters)->fetchAllAssociative();

        foreach ($brands as $row) {
            /** @var array{name: string, puzzles: int|string} $row */
            $words = SearchWordList::wordsOf(SearchText::fold($row['name']), self::MIN_LETTERS);

            foreach ($words as $word) {
                $puzzles[$word] = ($puzzles[$word] ?? 0) + (int) $row['puzzles'];
            }
        }

        return SearchWordList::fromCounts($puzzles);
    }
}
