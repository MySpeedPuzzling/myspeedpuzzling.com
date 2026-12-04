<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeagueSideTableResponse
{
    /** @var array<LeagueSideRowResponse> */
    public array $rows;

    /** @var array<LeagueSideTopResponse> */
    public array $topBySide;

    /**
     * @param array<LeagueSideRowResponse> $rows
     * @param array<LeagueSideTopResponse> $topBySide
     */
    public function __construct(
        public null|string $division,
        // how many teams of each side count (null = no side score yet)
        public null|int $k,
        public string $format,
        array $rows,
        array $topBySide,
    ) {
        $this->rows = $rows;
        $this->topBySide = $topBySide;
    }
}
