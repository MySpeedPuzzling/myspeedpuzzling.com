<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The paging of the "See all" photo grids and the size of the photo rows (docs/features/result-photos.md "As built:
 * phase 3"). A page number out of range is the nearest page there is - a link from a list that has since shrunk lands
 * on its last page, never on an empty one.
 */
readonly final class SharedResultPhotosPage
{
    /** The lazy frame of the photo rows (puzzle page, profile) */
    public const string STRIP_FRAME_ID = 'result-photos-strip';

    /** Photos in a row: 5 on a wide screen (the last one "+N"), the rest scrolls sideways on a phone */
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
