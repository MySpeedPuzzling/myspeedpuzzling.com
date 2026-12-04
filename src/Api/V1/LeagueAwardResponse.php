<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeagueAwardResponse
{
    /** @var array<LeagueAwardEntryResponse> */
    public array $entries;

    /**
     * @param array<LeagueAwardEntryResponse> $entries
     */
    public function __construct(
        public string $key,
        public null|string $division,
        public string $format,
        array $entries,
    ) {
        $this->entries = $entries;
    }
}
