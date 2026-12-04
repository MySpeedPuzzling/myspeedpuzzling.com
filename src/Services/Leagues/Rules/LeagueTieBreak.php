<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTieBreakContext;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `tieBreaks` (J20): an ordered list - the first that tells two rows with equal totals apart decides. An
 * empty list = they share the place.
 */
#[AutoconfigureTag]
interface LeagueTieBreak extends LeagueRule
{
    public const string FAMILY = 'tieBreaks';

    /**
     * < 0 when `$a` goes first, > 0 when `$b` does, 0 = this rule cannot tell them apart.
     *
     * @param array<string, mixed> $params
     */
    public function compare(LeagueRow $a, LeagueRow $b, LeagueTieBreakContext $context, array $params): int;
}
