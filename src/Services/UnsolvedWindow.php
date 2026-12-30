<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\CollectionPageRows;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the page "Unsolved puzzles" comes with: every one, or - a big list, for its owner - a part (Services\ListWindow)
 */
readonly final class UnsolvedWindow
{
    public function __construct(
        private UnsolvedRows $unsolvedRows,
        private ListWindow $listWindow,
        private string $unsolvedWindowAudience,
    ) {
    }

    /**
     * @return CollectionPageRows<UnsolvedPuzzleItem>
     */
    public function rowsOf(string $ownerId, bool $isOwn, Request $request): CollectionPageRows
    {
        $borrowed = $this->unsolvedRows->borrowed($ownerId);

        if ($isOwn && $this->listWindow->isOpenFor($this->unsolvedWindowAudience)) {
            $rows = $this->listWindow->rowsOf(
                $this->unsolvedRows->keysOf($ownerId, $borrowed),
                fn (array $keys): array => $this->unsolvedRows->ofKeys($ownerId, $keys, $borrowed),
                $request,
            );

            if ($rows !== null) {
                return $rows;
            }
        }

        $items = $this->unsolvedRows->all($ownerId, $borrowed);

        return new CollectionPageRows(array_map(static fn (UnsolvedPuzzleItem $item): string => $item->rowKey(), $items), $items);
    }
}
