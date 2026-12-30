<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\CollectionPageRows;
use SpeedPuzzling\Web\Results\OpenedLibraryList;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the page "Unsolved puzzles" comes with: every one, or - a big list - a part (Services\ListWindow). One
 * switch for its owner, another one for everybody else who may see it
 */
readonly final class UnsolvedWindow
{
    public function __construct(
        private UnsolvedRows $unsolvedRows,
        private ListWindow $listWindow,
        private string $unsolvedWindowAudience,
        private string $visitorListsWindowAudience,
    ) {
    }

    /**
     * @return CollectionPageRows<UnsolvedPuzzleItem>
     */
    public function rowsOf(OpenedLibraryList $opened, Request $request): CollectionPageRows
    {
        $ownerId = $opened->owner->playerId;
        $borrowed = $this->unsolvedRows->borrowed($ownerId);

        if ($this->listWindow->isOpenFor($opened->isOwn() ? $this->unsolvedWindowAudience : $this->visitorListsWindowAudience)) {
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
