<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * A page of "Who applauded": named rows, newest first; on the last page the number of applauders who stay unnamed
 * because they are private to the viewer ("and 3 private puzzlers"). Players the viewer blocks are neither listed nor
 * counted here.
 */
readonly final class ReactorsPage
{
    /**
     * @param list<Reactor> $reactors
     */
    public function __construct(
        public array $reactors,
        public bool $hasMore,
        public int $privateCount,
        public int $nextOffset,
        // Every applause of the result - the header's number (unfiltered, like every count)
        public int $total = 0,
    ) {
    }
}
