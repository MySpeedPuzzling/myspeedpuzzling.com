<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * One chosen rule strategy: its key and its params - the strategy's own param names in snake_case, always an object
 * (`{}` when it has none). Keys are open: a new strategy or param may appear.
 */
final class LeagueRuleChoiceResponse
{
    /**
     * @param \ArrayObject<string, mixed> $params
     */
    public function __construct(
        public string $key,
        public \ArrayObject $params,
    ) {
    }
}
