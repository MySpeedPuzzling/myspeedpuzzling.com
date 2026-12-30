<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Closure;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\CollectionPageRows;
use SpeedPuzzling\Web\Results\SolvedPuzzleOverview;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\CollectionWindowAudience;
use SpeedPuzzling\Web\Value\ShowAll;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the page of one's own list comes with: every one, or - of a big list - the first ones, while assets/far_rows.js gets
 * the list as data and the other rows when they are needed (docs/design-system/long-lists.md). Back brings the rows around the
 * reader's place instead of the first ones, with the same statements. Which list, and for whom: CollectionWindow, SolvedWindow, UnsolvedWindow.
 */
readonly final class ListWindow
{
    /**
     * A row is about 44 elements and 5 KB: with 300 of them the page has some 13,000 elements and 1.5 MB, and a phone begins to
     * feel it. Below that the page needs no second request, prints whole, and the browser's own search finds every row.
     */
    public const int FROM = 300;

    public function __construct(
        private RequestedKeptRows $requestedKeptRows,
        private Security $security,
    ) {
    }

    /**
     * @param string $audience nobody | admins | everybody, as the list's switch says
     */
    public function isOpenFor(string $audience): bool
    {
        return match (CollectionWindowAudience::fromSetting($audience)) {
            CollectionWindowAudience::Nobody => false,
            CollectionWindowAudience::Admins => $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS),
            CollectionWindowAudience::Everybody => true,
        };
    }

    /**
     * @template TItem of CollectionItemOverview|SolvedPuzzleOverview|UnsolvedPuzzleItem
     * @param list<string> $ids The whole list by the ids of its rows, in the page's order
     * @param Closure(list<string>): array<TItem> $rowsOf These rows of it, in the page's order
     * @return null|CollectionPageRows<TItem> null = no big list: its page has every row
     */
    public function rowsOf(array $ids, Closure $rowsOf, Request $request): null|CollectionPageRows
    {
        if (count($ids) < self::FROM) {
            return null;
        }

        $parts = (int) ceil(count($ids) / ShowAll::ROWS_IN_THE_PAGE);
        $part = min($parts, max(1, $request->query->getInt('part', 1)));
        $around = $part === 1 ? $this->requestedKeptRows->aroundPlace() : null;
        // What has left the list since is left out, the others stand around the place all the same
        $kept = array_values(array_intersect($around->puzzleIds ?? [], $ids));

        if ($around !== null && $kept !== []) {
            $inOrder = array_flip($kept);
            $items = array_values($rowsOf($kept));
            usort($items, static fn (CollectionItemOverview|SolvedPuzzleOverview|UnsolvedPuzzleItem $a, CollectionItemOverview|SolvedPuzzleOverview|UnsolvedPuzzleItem $b): int => $inOrder[self::keyOf($a)] <=> $inOrder[self::keyOf($b)]);

            return new CollectionPageRows(
                listedIds: $ids,
                items: $items,
                fetchesRows: true,
                parts: $parts,
                around: $around,
            );
        }

        return new CollectionPageRows(
            listedIds: $ids,
            items: $rowsOf(array_slice($ids, ($part - 1) * ShowAll::ROWS_IN_THE_PAGE, ShowAll::ROWS_IN_THE_PAGE)),
            fetchesRows: $part === 1,
            part: $part,
            parts: $parts,
        );
    }

    private static function keyOf(CollectionItemOverview|SolvedPuzzleOverview|UnsolvedPuzzleItem $item): string
    {
        return $item instanceof UnsolvedPuzzleItem ? $item->rowKey() : $item->puzzleId;
    }
}
