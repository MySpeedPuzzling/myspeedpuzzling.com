<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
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
     * Teams hidden from the viewer (`LeagueEntrantInput::$hiddenFromViewer`) are skipped before the line is cut, so the
     * next one moves up.
     *
     * @param array<string, mixed> $params
     */
    public function award(LeagueTable $table, LeagueInput $input, array $params): LeagueAwardLine;

    /**
     * The unit of the line's values.
     *
     * @param array<string, mixed> $params
     */
    public function valueFormat(array $params): LeagueValueFormat;
}
