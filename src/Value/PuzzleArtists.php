<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A puzzle's artists as a read query returns them, in order: `sql()` is the one subselect every query uses (json list
 * of {id, name}, ordered by position) - the moderators' record queries feed `ids()` into PuzzleRecordVersion, which must
 * see them exactly as Puzzle::artistIds() does.
 */
readonly final class PuzzleArtists
{
    /**
     * @param list<array{id: string, name: string, slug?: string}> $artists `slug` only from sql(withSlugs: true)
     */
    public function __construct(
        public array $artists = [],
    ) {
    }

    /**
     * The artists of the puzzle `$puzzleIdColumn` names, as a json list - '[]' for none. `$withSlugs` adds each one's
     * slug (the puzzle page links the artist pages) - the record queries and the internal API keep {id, name}.
     */
    public static function sql(string $puzzleIdColumn, bool $withSlugs = false): string
    {
        $slug = $withSlugs ? ", 'slug', artist.slug" : '';

        return <<<SQL
(SELECT COALESCE(json_agg(json_build_object('id', artist.id, 'name', artist.name{$slug}) ORDER BY puzzle_artist.position, puzzle_artist.artist_id), '[]'::json)
    FROM puzzle_artist
    INNER JOIN artist ON artist.id = puzzle_artist.artist_id
    WHERE puzzle_artist.puzzle_id = {$puzzleIdColumn})
SQL;
    }

    /**
     * True for a puzzle whose artists are hidden at :now - the puzzle or its picture kept hidden (hide_until /
     * hide_image_until in the future), the rule that masks its codes on the puzzle page (PuzzleOverview). Such a
     * puzzle never counts for its artists. Bind :now as 'Y-m-d H:i:s'.
     */
    public static function sqlHidden(string $puzzleAlias): string
    {
        // IS NOT NULL first: a comparison with NULL makes the whole condition NULL - and NOT NULL is not true
        return "(({$puzzleAlias}.hide_until IS NOT NULL AND {$puzzleAlias}.hide_until > :now::timestamp)"
            . " OR ({$puzzleAlias}.hide_image_until IS NOT NULL AND {$puzzleAlias}.hide_image_until > :now::timestamp))";
    }

    public static function fromJson(mixed $json): self
    {
        $decoded = is_string($json) ? json_decode($json, true) : $json;

        if (is_array($decoded) === false) {
            return new self();
        }

        $artists = [];

        foreach ($decoded as $artist) {
            if (is_array($artist) && is_string($artist['id'] ?? null) && is_string($artist['name'] ?? null)) {
                $artists[] = is_string($artist['slug'] ?? null)
                    ? ['id' => strtolower($artist['id']), 'name' => $artist['name'], 'slug' => $artist['slug']]
                    : ['id' => strtolower($artist['id']), 'name' => $artist['name']];
            }
        }

        return new self($artists);
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_column($this->artists, 'id');
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_column($this->artists, 'name');
    }

    public function isEmpty(): bool
    {
        return $this->artists === [];
    }

    /**
     * The names folded like the search keys (SearchText::fold()), one line each - appended to a list item's
     * `data-search`, so the lists' text filter finds a puzzle by its artist too. '' without artists.
     */
    public function searchLines(): string
    {
        $lines = '';

        foreach ($this->names() as $name) {
            $folded = SearchText::fold($name);

            if ($folded !== '') {
                $lines .= $folded . "\n";
            }
        }

        return $lines;
    }

    /**
     * {id, name} of each, in order - the lists' `data-artists` (collection_filter_controller.js)
     *
     * @return list<array{id: string, name: string}>
     */
    public function idsAndNames(): array
    {
        return array_map(
            static fn (array $artist): array => ['id' => $artist['id'], 'name' => $artist['name']],
            $this->artists,
        );
    }
}
