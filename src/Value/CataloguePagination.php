<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Numbered pagination of the catalogue pages (brand hub, pieces hub, brand × pieces).
 *
 * Page 1 lives at the page's own URL and pages 2+ at a localised /page/{n} path
 * segment, so every page canonicalises to itself with correct hreflang alternates
 * (base.html.twig builds both from the route parameters). The links are plain
 * <a href> for crawlers: previous, next, first and last.
 */
readonly final class CataloguePagination
{
    public const int PER_PAGE = 48;

    /** From this many pages on "First" and "Last" stand beside the arrows (_page_numbers.html.twig) */
    public const int JUMPS_FROM = 6;

    public int $totalPages;

    public function __construct(
        public int $page,
        public int $totalItems,
        public int $perPage = self::PER_PAGE,
    ) {
        $this->totalPages = max(1, (int) ceil($totalItems / $perPage));
    }

    /**
     * Page 1 always exists (an empty catalogue still renders its page), any
     * other page only when it holds at least one item.
     */
    public function exists(): bool
    {
        return $this->page >= 1 && $this->page <= $this->totalPages;
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    public function isFirstPage(): bool
    {
        return $this->page === 1;
    }

    public function hasPreviousPage(): bool
    {
        return $this->page > 1;
    }

    public function hasNextPage(): bool
    {
        return $this->page < $this->totalPages;
    }

    public function previousPage(): int
    {
        return max(1, $this->page - 1);
    }

    public function nextPage(): int
    {
        return min($this->totalPages, $this->page + 1);
    }

    /**
     * 1-based position of the first item on this page ("Puzzles 49–96 of 6,075").
     */
    public function firstItem(): int
    {
        return $this->totalItems === 0 ? 0 : $this->offset() + 1;
    }

    public function lastItem(): int
    {
        return min($this->totalItems, $this->offset() + $this->perPage);
    }
}
