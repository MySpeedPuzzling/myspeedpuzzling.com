<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Artist;

/**
 * A puzzle's artists as a change request holds them (docs/features/artists/README.md "Suggest a change"), in order:
 * `[{id, name}]` - an existing artist by its id (with its name then, shown when it is gone), or a typed name nobody
 * has with `id` null. A new name stays a name until the proposal is approved: the approval creates it through
 * ArtistResolver, so a rejected or outdated proposal leaves no artist behind.
 *
 * PuzzleChangeRequest::$proposedArtists (null = not proposed, [] = every artist removed) and $originalArtists (the
 * puzzle's artists when it was filed). Two lists are the same when every place holds the same artist - by id, or by
 * the folded name for a name.
 */
readonly final class ChangeRequestArtists
{
    /**
     * @param list<array{id: null|string, name: string}> $artists
     */
    public function __construct(
        public array $artists = [],
    ) {
    }

    /**
     * @param array<mixed> $stored
     */
    public static function fromArray(array $stored): self
    {
        $artists = [];

        foreach ($stored as $artist) {
            if (is_array($artist) === false || is_string($artist['name'] ?? null) === false) {
                continue;
            }

            $id = $artist['id'] ?? null;
            $artists[] = ['id' => is_string($id) && $id !== '' ? strtolower($id) : null, 'name' => $artist['name']];
        }

        return new self($artists);
    }

    /**
     * Null for null (not proposed) - a json list of a query, or the decoded list.
     */
    public static function fromJson(mixed $json): null|self
    {
        $decoded = is_string($json) ? json_decode($json, true) : $json;

        return is_array($decoded) ? self::fromArray($decoded) : null;
    }

    /**
     * @param list<Artist> $artists
     */
    public static function fromArtists(array $artists): self
    {
        return new self(array_map(
            static fn (Artist $artist): array => ['id' => strtolower($artist->id->toString()), 'name' => $artist->name],
            $artists,
        ));
    }

    public static function fromPuzzleArtists(PuzzleArtists $artists): self
    {
        return new self(array_map(
            static fn (array $artist): array => ['id' => $artist['id'], 'name' => $artist['name']],
            $artists->artists,
        ));
    }

    /**
     * The list as stored, read back by the review with the artists' names of now: an artist renamed since shows its
     * new name, one deleted since (no puzzle had it) its name then with `id` null - approving it creates the artist
     * again by that name. Null for a null column (not proposed), '[]' for an empty list.
     */
    public static function sql(string $column): string
    {
        return <<<SQL
CASE WHEN {$column} IS NULL THEN NULL ELSE (
    SELECT COALESCE(json_agg(json_build_object('id', proposed_artist.id, 'name', COALESCE(proposed_artist.name, element.value->>'name')) ORDER BY element.ordinality), '[]'::json)
    FROM jsonb_array_elements({$column}) WITH ORDINALITY AS element(value, ordinality)
    LEFT JOIN artist proposed_artist ON proposed_artist.id = CAST(element.value->>'id' AS uuid)
) END
SQL;
    }

    /**
     * @return list<array{id: null|string, name: string}>
     */
    public function toArray(): array
    {
        return $this->artists;
    }

    /**
     * What tells the places apart, in order: `id:<id>` for an artist, `name:<folded name>` for a typed name.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(
            static fn (array $artist): string => $artist['id'] !== null ? 'id:' . $artist['id'] : 'name:' . ArtistName::key($artist['name']),
            $this->artists,
        );
    }

    public function equals(self $other): bool
    {
        return $this->keys() === $other->keys();
    }

    /**
     * Whether the puzzle has exactly these artists, in this order - a typed name counts as the artist of that folded
     * name - main or other (created or given that other name since by another proposal or an edit).
     *
     * @param list<Artist> $artists
     */
    public function sameAs(array $artists): bool
    {
        if (count($artists) !== count($this->artists)) {
            return false;
        }

        foreach ($artists as $index => $artist) {
            $mine = $this->artists[$index];
            $same = $mine['id'] !== null
                ? $mine['id'] === strtolower($artist->id->toString())
                : in_array(ArtistName::key($mine['name']), $artist->allNameKeys(), true);

            if ($same === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * The duplicate artist merged into another one: the survivor takes its place, each artist once (the first place).
     */
    public function withArtistMergedInto(string $duplicateId, Artist $into): self
    {
        $duplicateId = strtolower($duplicateId);
        $intoId = strtolower($into->id->toString());
        $artists = [];
        $seen = [];

        foreach ($this->artists as $artist) {
            if ($artist['id'] === $duplicateId) {
                $artist = ['id' => $intoId, 'name' => $into->name];
            }

            $key = $artist['id'] !== null ? 'id:' . $artist['id'] : 'name:' . ArtistName::key($artist['name']);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $artists[] = $artist;
        }

        return new self($artists);
    }

    public function mentions(string $artistId): bool
    {
        return in_array(strtolower($artistId), array_column($this->artists, 'id'), true);
    }

    /**
     * As a form or the approval sends them on (ArtistChoices): an id, or NEW_PREFIX + the name for a typed name.
     *
     * @return list<string>
     */
    public function toSubmitted(): array
    {
        return array_map(
            static fn (array $artist): string => $artist['id'] ?? ArtistChoices::NEW_PREFIX . $artist['name'],
            $this->artists,
        );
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
}
