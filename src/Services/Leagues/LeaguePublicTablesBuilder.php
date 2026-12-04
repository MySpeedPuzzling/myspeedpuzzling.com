<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeaguePublicTables;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\LeagueView;

/**
 * The public league table part (leagues PUB): a public LeagueView with its rules line - each chosen strategy's
 * explain() with its validated params (LeagueRulesResolver: an unknown key reads as the family default, never a 500).
 */
readonly final class LeaguePublicTablesBuilder
{
    public function __construct(
        private LeagueRulesResolver $leagueRulesResolver,
    ) {
    }

    public function build(LeagueView $view): LeaguePublicTables
    {
        $resolved = $this->leagueRulesResolver->resolve($view->rules);
        $explain = static fn (LeagueResolvedRule $rule) => $rule->rule->explain($rule->params);

        $awardRules = [];

        foreach ($resolved->awards as $award) {
            $awardRules[$award->rule->key()] = $explain($award);
        }

        return new LeaguePublicTables(
            view: $view,
            rules: [
                $explain($resolved->scoring),
                $explain($resolved->count),
                $explain($resolved->missedWeek),
                ...array_map($explain, $resolved->tieBreaks),
            ],
            sidesRule: $view->result->groupTables !== [] ? $explain($resolved->sides) : null,
            awardRules: $awardRules,
        );
    }
}
