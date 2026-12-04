<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `awards` (J20): an award line (vs expected, most improved, best single week, perfect attendance…) -
 * many may be on, never a ranking input.
 */
#[AutoconfigureTag]
interface LeagueAward extends LeagueRule
{
    public const string FAMILY = 'awards';

    /**
     * @param array<string, mixed> $params
     */
    public function award(LeagueTable $table, LeagueInput $input, array $params): LeagueAwardLine;
}
