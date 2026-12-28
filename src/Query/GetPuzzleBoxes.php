<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\PuzzleInBox;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;
use SpeedPuzzling\Web\Value\PuzzleSearchQuery;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * The boxes a puzzle comes in together with others (docs/features/multi-box/README.md) - the strip on its page.
 *
 * Secret and unapproved puzzles are not in it, not even as a number, and neither is a puzzle whose picture is still
 * hidden: its box would tell what it is, like its codes would - so it has no box on its own page either. A box with nobody
 * else to show is left out.
 */
readonly final class GetPuzzleBoxes
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * One statement over the indexes of puzzle_box_item.
     *
     * @return list<PuzzleBoxView>
     */
    public function ofPuzzle(string $puzzleId): array
    {
        return $this->views(<<<'SQL'
puzzle_box.id IN (
    SELECT mine.puzzle_box_id
    FROM puzzle_box_item mine
    INNER JOIN puzzle this_puzzle ON this_puzzle.id = mine.puzzle_id
    WHERE mine.puzzle_id IN (:knownIds)
        AND (this_puzzle.hide_until IS NULL OR this_puzzle.hide_until <= :now::timestamp)
        AND (this_puzzle.hide_image_until IS NULL OR this_puzzle.hide_image_until <= :now::timestamp)
)
SQL, [$puzzleId]);
    }

    /**
     * The box itself (its own page). Null also when it has nobody but secret or unapproved puzzles to show.
     */
    public function byId(string $boxId): null|PuzzleBoxView
    {
        return Uuid::isValid($boxId) ? $this->views('puzzle_box.id = :boxId', [], ['boxId' => $boxId])[0] ?? null : null;
    }

    /**
     * @param list<string> $boxIds
     * @param list<string> $puzzleIds Shown in their box also when not approved yet - the caller shows them anyway
     * @return list<PuzzleBoxView>
     */
    public function byIds(array $boxIds, array $puzzleIds = []): array
    {
        $boxIds = array_values(array_filter($boxIds, Uuid::isValid(...)));

        return $boxIds === [] ? [] : $this->views('puzzle_box.id IN (:boxIds)', $puzzleIds, ['boxIds' => $boxIds]);
    }

    /**
     * The boxes whose every puzzle is among these (a collection shows such a box as one card). A puzzle is in one of the
     * returned boxes at most: the bigger box wins, else the one confirmed first.
     *
     * @param list<string> $puzzleIds
     * @return list<PuzzleBoxView>
     */
    public function fullAmong(array $puzzleIds): array
    {
        if (count($puzzleIds) < 2) {
            return [];
        }

        $free = array_fill_keys($puzzleIds, true);
        $boxes = array_filter(
            $this->views(<<<'SQL'
puzzle_box.id IN (
    SELECT held.puzzle_box_id
    FROM puzzle_box_item held
    WHERE held.puzzle_id IN (:knownIds) AND held.whole_as_one = false
    GROUP BY held.puzzle_box_id
    HAVING count(*) > 1
)
SQL, $puzzleIds),
            static fn (PuzzleBoxView $box): bool => $box->count() > 1,
        );
        usort($boxes, static fn (PuzzleBoxView $a, PuzzleBoxView $b): int => $b->count() <=> $a->count());

        $full = [];

        foreach ($boxes as $box) {
            $ids = array_fill_keys($box->puzzleIds(), true);

            if (array_diff_key($ids, $free) === []) {
                $full[] = $box;
                $free = array_diff_key($free, $ids);
            }
        }

        return $full;
    }

    /**
     * The boxes one of whose names holds what was typed: the whole name first, then a name that begins with it, then the others, the
     * newest first in each - exactly the boxes the puzzle search finds puzzles
     * by (PuzzleTextSearch::boxTest()), so nothing is asked for one or two letters.
     *
     * @param null|list<string> $puzzleIds Only boxes with one of these inside
     * @return list<PuzzleBoxView>
     */
    public function named(string $typed, null|array $puzzleIds = null): array
    {
        $query = PuzzleSearchQuery::fromUserInput($typed);

        $patterns = [];

        foreach ($query->boxContains() as $index => $pattern) {
            $patterns['name' . $index] = $pattern;
        }

        if ($patterns === [] || $puzzleIds === []) {
            return [];
        }

        $isNamed = '(' . implode(' OR ', array_map(static fn (string $parameter): string => 'puzzle_box.name_key LIKE :' . $parameter, array_keys($patterns))) . ')';
        $boxes = $puzzleIds === null
            ? $this->views($isNamed, [], $patterns)
            : $this->views(<<<SQL
{$isNamed}
    AND puzzle_box.id IN (SELECT found.puzzle_box_id FROM puzzle_box_item found WHERE found.puzzle_id IN (:puzzleIds))
SQL, [], [...$patterns, 'puzzleIds' => $puzzleIds]);

        $texts = [$query->folded, ...SearchText::punctuationVariants($query->folded)];
        $rank = static function (PuzzleBoxView $box) use ($texts): int {
            $names = explode("\n", trim(PuzzleSearchKeys::boxNames($box->name, $box->alternativeNames), "\n"));

            if (array_intersect($names, $texts) !== []) {
                return 0;
            }

            return array_any($names, static fn (string $name): bool => array_any($texts, static fn (string $text): bool => str_starts_with($name, $text))) ? 1 : 2;
        };
        // They came in the order they were confirmed
        $byRank = [[], [], []];

        foreach (array_reverse($boxes) as $box) {
            $byRank[$rank($box)][] = $box;
        }

        return array_merge(...$byRank);
    }

    /**
     * The boxes a scanned barcode is printed on: the box carries it, or at least two of its puzzles do. A code only one
     * puzzle of a box carries is that puzzle's own.
     *
     * @param list<string> $puzzleIds What the barcode found (SearchPuzzle::allByEan()) - shown in their box also when
     *     not approved yet, the scan shows them anyway
     * @return list<PuzzleBoxView>
     */
    public function ofBarcode(string $ean, array $puzzleIds): array
    {
        $digits = ltrim(preg_replace('/\D/', '', $ean) ?? '', '0');

        if ($digits === '') {
            return [];
        }

        return $this->views(<<<'SQL'
puzzle_box.id IN (
    SELECT printed.id
    FROM puzzle_box printed
    WHERE :digits IN (SELECT ltrim(code, '0') FROM unnest(string_to_array(replace(COALESCE(printed.ean, ''), ' ', ''), ',')) AS code)
    UNION
    SELECT found.puzzle_box_id
    FROM puzzle_box_item found
    WHERE found.puzzle_id IN (:knownIds)
    GROUP BY found.puzzle_box_id
    HAVING count(*) > 1
)
SQL, $puzzleIds, ['digits' => $digits]);
    }

    /**
     * @param list<string> $knownIds Puzzles shown although not approved yet
     * @param array<string, string|list<string>> $parameters
     * @return list<PuzzleBoxView>
     */
    private function views(string $whichBoxes, array $knownIds, array $parameters = []): array
    {
        /**
         * @var list<array{
         *     box_id: string,
         *     box_name: string,
         *     box_name_language: null|string,
         *     box_alternative_names: null|string,
         *     box_image: null|string,
         *     missing: int,
         *     puzzles_count: int,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_image: null|string,
         *     pieces_count: int,
         *     brand_name: null|string,
         *     label: null|string,
         *     whole_as_one: bool,
         * }> $rows
         */
        $rows = $this->database
            ->executeQuery(<<<SQL
SELECT
    puzzle_box.id AS box_id,
    puzzle_box.name AS box_name,
    puzzle_box.name_language AS box_name_language,
    puzzle_box.alternative_names AS box_alternative_names,
    -- The photo shows every puzzle inside, and a gap would tell that one of them is hidden
    CASE WHEN inside.hides_one THEN NULL ELSE puzzle_box.image END AS box_image,
    CASE WHEN inside.hides_one THEN 0 ELSE GREATEST(puzzle_box.puzzles_count - inside.known, 0) END AS missing,
    puzzle_box.puzzles_count,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.image AS puzzle_image,
    puzzle.pieces_count,
    manufacturer.name AS brand_name,
    item.label,
    item.whole_as_one
FROM puzzle_box
CROSS JOIN LATERAL (
    SELECT
        -- PuzzleBoxPlace::countInside() in SQL: "Day 4" twice is one day the catalogue has twice
        count(DISTINCT COALESCE(CAST(CAST(substring(place.label FROM '[0-9]+') AS numeric) AS text), place.label, CAST(place.puzzle_id AS text)))
            FILTER (WHERE place.whole_as_one = false) AS known,
        COALESCE(bool_or(GREATEST(held.hide_until, held.hide_image_until) > :now::timestamp), false) AS hides_one
    FROM puzzle_box_item place
    INNER JOIN puzzle held ON held.id = place.puzzle_id
    WHERE place.puzzle_box_id = puzzle_box.id
) inside
INNER JOIN puzzle_box_item item ON item.puzzle_box_id = puzzle_box.id
INNER JOIN puzzle ON puzzle.id = item.puzzle_id
    AND (puzzle.approved = true OR puzzle.id IN (:knownIds))
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
    AND (puzzle.hide_image_until IS NULL OR puzzle.hide_image_until <= :now::timestamp)
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE {$whichBoxes}
ORDER BY puzzle_box.confirmed_at, puzzle_box.id, item.position, item.id
SQL, [
                ...$parameters,
                // Never an empty list
                'knownIds' => $knownIds === [] ? [Uuid::NIL] : $knownIds,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ], ['knownIds' => ArrayParameterType::STRING, 'boxIds' => ArrayParameterType::STRING, 'puzzleIds' => ArrayParameterType::STRING])
            ->fetchAllAssociative();

        $names = [];
        $facts = [];
        $puzzles = [];
        $wholes = [];

        foreach ($rows as $row) {
            $boxId = $row['box_id'];
            $names[$boxId] = $row['box_name'];
            $facts[$boxId] ??= [
                'image' => $row['box_image'],
                'missing' => $row['missing'],
                'inside' => $row['puzzles_count'],
                'language' => $row['box_name_language'],
                'otherNames' => PuzzleNames::fromJson($row['box_alternative_names']),
            ];
            $puzzle = new PuzzleInBox(
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleImage: $row['puzzle_image'],
                piecesCount: $row['pieces_count'],
                label: $row['label'],
                wholeAsOne: $row['whole_as_one'],
                number: $row['whole_as_one'] ? 0 : count($puzzles[$boxId] ?? []) + 1,
                brandName: $row['brand_name'],
            );

            if ($puzzle->wholeAsOne) {
                $wholes[$boxId][] = $puzzle;
            } else {
                $puzzles[$boxId][] = $puzzle;
            }
        }

        $boxes = [];

        foreach ($names as $boxId => $name) {
            $fact = $facts[$boxId];
            $box = new PuzzleBoxView(
                $boxId,
                $name,
                $puzzles[$boxId] ?? [],
                $wholes[$boxId] ?? [],
                $fact['image'],
                $fact['missing'],
                $fact['inside'],
                $fact['otherNames'],
                $fact['language'],
            );

            if (count($box->puzzles) + count($box->wholes) > 1) {
                $boxes[] = $box;
            }
        }

        return $boxes;
    }
}
