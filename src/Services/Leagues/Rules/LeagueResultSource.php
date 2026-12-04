<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The named seam for where a league's results come from (J20). This delivery has one source - the organiser's official
 * round results, read by LeagueReader - and no registry; a future source (e.g. players' own times on designated puzzles
 * in a date window) implements this and gets a family in LeagueRules then.
 */
#[AutoconfigureTag]
interface LeagueResultSource extends LeagueRule
{
    public const string FAMILY = 'resultSource';
}
