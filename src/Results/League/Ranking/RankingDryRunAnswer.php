<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Value\League\Ranking\RankingWho;

/**
 * Whose new lines would be (RankingDryRun): the answer per line, the person it would go to (nobody while it waits) and
 * everybody's name - somebody new has an id of this answer only.
 */
readonly final class RankingDryRunAnswer
{
    /**
     * @param array<array-key, RankingWho> $who line key => answer
     * @param array<array-key, string> $personIds line key => person id
     * @param array<string, string> $names person id => name
     */
    public function __construct(
        public array $who,
        public array $personIds,
        public array $names,
    ) {
    }
}
