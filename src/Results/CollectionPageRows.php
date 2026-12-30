<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RowsAroundPlace;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rows the page of a collection or of another list comes with (Services\ListWindow): all of them, or a part while the script
 * fetches the rest
 *
 * @template-covariant TItem of CollectionItemOverview|SolvedPuzzleOverview|UnsolvedPuzzleItem
 */
readonly final class CollectionPageRows
{
    /**
     * @param list<string> $listedIds The puzzles of the whole list (of "Unsolved puzzles" UnsolvedPuzzleItem::rowKey()), in the page's order
     * @param array<TItem> $items The rows in the page
     * @param bool $fetchesRows The page has the first rows alone, its script knows the rest
     * @param int $part 1 = the page itself; 2 and up only by the plain link of a page without its script
     * @param null|RowsAroundPlace $around Back: the items are not the first ones, but what is left of these
     */
    public function __construct(
        public array $listedIds,
        public array $items,
        public bool $fetchesRows = false,
        public int $part = 1,
        public int $parts = 1,
        public null|RowsAroundPlace $around = null,
    ) {
    }

    /**
     * The page around somebody's place is of that one request: nobody keeps it
     */
    public function answer(): null|Response
    {
        return $this->around === null ? null : new Response(headers: ['Cache-Control' => 'private, no-store']);
    }

    /**
     * @param null|CollectionRowFacts $facts Of a collection: its complete boxes, null = a list without boxes
     * @return array<string, mixed>
     */
    public function templateParameters(null|CollectionRowFacts $facts = null): array
    {
        return [
            ...($this->around === null || $facts === null ? [] : ['asked_boxes' => $facts->boxesOf($this->around->boxIds)]),
            'is_around_place' => $this->around !== null,
            'listed_ids' => $this->listedIds,
            'fetches_rows' => $this->fetchesRows,
            'part' => $this->part,
            'parts' => $this->parts,
        ];
    }
}
