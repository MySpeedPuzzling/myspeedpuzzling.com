<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The paging of the "See all" photo grids (docs/features/result-photos.md "As built: phase 3"). A page number out of
 * range is the nearest page there is - a link from a list that has since shrunk lands on its last page, never on an
 * empty one.
 */
readonly final class SharedResultPhotosPage
{
    /** Photos in a profile's row: one line of 6 / 8 / 10 on a wider screen (the last one "+N"), a phone scrolls them all */
    public const int STRIP_LIMIT = 12;

        /** Divisible by the grid's 2, 3, 5 and 6 columns */
    public const int PAGE_SIZE = 30;

    public function __construct(
        public int $number,
        public int $pages,
    ) {
    }

    public static function fromRequest(mixed $page, int $photosCount): self
    {
        $pages = max(1, (int) ceil($photosCount / self::PAGE_SIZE));
        $number = is_numeric($page) ? (int) $page : 1;

        return new self(min(max(1, $number), $pages), $pages);
    }

    public function offset(): int
    {
        return ($this->number - 1) * self::PAGE_SIZE;
    }

    public function hasPrevious(): bool
    {
        return $this->number > 1;
    }

    public function hasNext(): bool
    {
        return $this->number < $this->pages;
    }
}
