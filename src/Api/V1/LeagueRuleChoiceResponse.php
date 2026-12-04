<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * One chosen rule strategy: its key and its params as stored (param names as the strategy defines them).
 */
final class LeagueRuleChoiceResponse
{
    /**
     * @param array<string, mixed> $params
     */
    public function __construct(
        public string $key,
        public array $params,
    ) {
    }
}
