<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * What the league's public table part renders (templates/league/_tables.html.twig - the page, the `league_table`
 * fragment and the embed): the public LeagueView and the rules, built from each chosen strategy's explain() - never
 * from a strategy key (J20) - and per division the grid's state (LeaguePublicTableState).
 */
readonly final class LeaguePublicTables
{
    /**
     * @param list<TranslatableMessage> $rules scoring, which weeks count, a missed week, the tie-breaks - in that order
     * @param array<string, TranslatableMessage> $awardRules award key => its explanation
     * @param list<LeaguePublicTableState> $states one per table of the view's result, in its order
     */
    public function __construct(
        public LeagueView $view,
        public array $rules,
        public null|TranslatableMessage $sidesRule,
        public array $awardRules,
        public array $states = [],
        // The count policy's explain() (one of $rules) - "How scoring works" says it with describe() instead
        public null|TranslatableMessage $countRule = null,
    ) {
    }
}
