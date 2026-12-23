<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * What the import adds to one round - the confirm button's "Solo 14 · Pairs 5 pairs".
 */
readonly final class ParticipantImportRoundSummary
{
    public function __construct(
        public string $roundId,
        public string $roundName,
        public RoundCategory $category,
        /** Round entries the import adds */
        public int $people,
        /** Pairs/teams those entries go into (new or existing ones) */
        public int $teams,
        /** Entries of a pair/team round without a pair/team */
        public int $withoutTeam,
    ) {
    }
}
