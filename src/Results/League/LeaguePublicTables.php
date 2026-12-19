<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * What the league's public table part renders (templates/league/_tables.html.twig - the page, the `league_table`
 * fragment and the embed): the public LeagueView, the rules of its sides and awards, built from each chosen strategy's
 * explain() - never from a strategy key (J20) - and per division the grid's state (LeaguePublicTableState).
 */
readonly final class LeaguePublicTables
{
    /**
     * @param array<string, TranslatableMessage> $awardRules award key => its explanation
     * @param list<LeaguePublicTableState> $states one per table of the view's result, in its order
     * @param null|LeaguePointsTable $pointsTable the points by place per division, when the divisions have their own
     * @param null|LeaguePublicTableState $overallState the grid's state of the overall table (`view->result->overall`)
     */
    public function __construct(
        public LeagueView $view,
        public null|TranslatableMessage $sidesRule,
        public array $awardRules,
        public array $states = [],
        public null|LeaguePointsTable $pointsTable = null,
        public null|LeaguePublicTableState $overallState = null,
    ) {
    }
}
