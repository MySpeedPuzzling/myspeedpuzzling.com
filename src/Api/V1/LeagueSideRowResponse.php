<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeagueSideRowResponse
{
    /** @var array<LeagueSideWeekResponse> */
    public array $weeks;

    /**
     * @param array<LeagueSideWeekResponse> $weeks
     */
    public function __construct(
        public string $name,
        public null|int $rank,
        public null|int $total,
        public null|string $totalText,
        array $weeks,
    ) {
        $this->weeks = $weeks;
    }
}
