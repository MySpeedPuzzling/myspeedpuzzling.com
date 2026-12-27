<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One true thing about the newest result on the own profile (Services\NewestResultFact)
 */
readonly final class ResultFact
{
    /**
     * @param array<string, int|string> $parameters
     */
    public function __construct(
        public string $messageKey,
        public array $parameters = [],
    ) {
    }
}
