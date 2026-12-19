<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Unofficial results past their retention (PruneUnofficialResults) - the rows go, their photos after the commit
 */
readonly final class DeleteUnofficialResults
{
    /**
     * @param list<string> $resultIds
     */
    public function __construct(
        public array $resultIds,
    ) {
    }
}
