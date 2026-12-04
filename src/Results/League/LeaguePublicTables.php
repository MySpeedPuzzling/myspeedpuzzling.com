<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * What the league's public table part renders (templates/league/_tables.html.twig - the page, the `league_table`
 * fragment and the embed): the public LeagueView and the rules line, built from each chosen strategy's explain() - never
 * from a strategy key (J20).
 */
readonly final class LeaguePublicTables
{
    /**
     * @param list<TranslatableMessage> $rules scoring, which weeks count, a missed week, the tie-breaks - in that order
     * @param array<string, TranslatableMessage> $awardRules award key => its explanation
     */
    public function __construct(
        public LeagueView $view,
        public array $rules,
        public null|TranslatableMessage $sidesRule,
        public array $awardRules,
    ) {
    }
}
