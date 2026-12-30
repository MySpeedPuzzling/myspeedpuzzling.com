<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;

/**
 * The rows that stood around the reader's place when the page of a big collection was left (assets/kept_rows.js), in the order
 * they were seen. Only what is asked for: the list itself decides which of them it still has (Services\CollectionWindow).
 */
final readonly class RowsAroundPlace
{
    /** As many as the page comes with otherwise */
    public const int UP_TO = ShowAll::ROWS_IN_THE_PAGE;

    /**
     * @param non-empty-list<string> $puzzleIds
     * @param list<string> $boxIds
     */
    public function __construct(
        public array $puzzleIds,
        public array $boxIds,
    ) {
    }

    /**
     * Null for anything that is not a short list of ids: the page then comes with its first rows
     */
    public static function tryFrom(mixed $puzzleIds, mixed $boxIds): null|self
    {
        $puzzleIds = self::idsIn($puzzleIds);
        $boxIds = self::idsIn($boxIds);

        if ($puzzleIds === null || $boxIds === null || $puzzleIds === [] || count($puzzleIds) + count($boxIds) > self::UP_TO) {
            return null;
        }

        return new self($puzzleIds, $boxIds);
    }

    /**
     * @return null|list<string>
     */
    private static function idsIn(mixed $ids): null|array
    {
        if (is_string($ids) === false) {
            return null;
        }

        $ids = $ids === '' ? [] : array_values(array_unique(array_map(strtolower(...), explode('.', $ids))));

        return array_all($ids, static fn (string $id): bool => Uuid::isValid($id)) ? $ids : null;
    }
}
