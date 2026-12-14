<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The one true, good fact under the recap's zone bar (RecapGoodNewsPicker)
 */
final readonly class RecapGoodNews
{
    /**
     * @param array<string, int|string> $params
     */
    public function __construct(
        public string $key,
        public array $params = [],
    ) {
    }
}
