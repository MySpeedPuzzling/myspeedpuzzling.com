<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The rows a collection's page comes with (Services\CollectionWindow): all of them, or a part while the script fetches the rest
 */
readonly final class CollectionPageRows
{
    /**
     * @param list<string> $listedIds The puzzles of the whole list, in the page's order
     * @param array<CollectionItemOverview> $items The rows in the page
     * @param bool $fetchesRows The page has the first rows alone, its script knows the rest
     * @param int $part 1 = the page itself; 2 and up only by the plain link of a page without its script
     */
    public function __construct(
        public array $listedIds,
        public array $items,
        public bool $fetchesRows = false,
        public int $part = 1,
        public int $parts = 1,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function templateParameters(): array
    {
        return [
            'listed_ids' => $this->listedIds,
            'fetches_rows' => $this->fetchesRows,
            'part' => $this->part,
            'parts' => $this->parts,
        ];
    }
}
