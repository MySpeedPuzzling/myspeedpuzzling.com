<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The slides and stages of events over for good (PruneOnlineSlides) - rows only, in one transaction; their files are
 * swept afterwards as no longer referenced
 */
readonly final class DeleteOnlineSlidesOfCompetitions
{
    /**
     * @param list<string> $competitionIds
     */
    public function __construct(
        public array $competitionIds,
    ) {
    }
}
