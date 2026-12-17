<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A league's rules as its organiser reads them in the settings: the choice of each family in a few words, and what they
 * mean together. Every word comes from the strategies themselves (J20) - never from a strategy key.
 */
readonly final class LeagueRulesInWords
{
    public function __construct(
        private LeagueRulesResolver $leagueRulesResolver,
    ) {
    }

    /**
     * @param int $weeks the weeks of the league that count
     *
     * @return array<string, list<TranslatableMessage>> family => its choice - nothing for a list family with none on
     */
    public function choices(LeagueRules $rules, int $weeks): array
    {
        $resolved = $this->leagueRulesResolver->resolve($rules);
        $name = static fn (LeagueResolvedRule $rule): TranslatableMessage => new TranslatableMessage($rule->rule->nameKey());

        return [
            LeagueRules::SCORING => [$name($resolved->scoring)],
            LeagueRules::COUNT => [$weeks > 0 ? $resolved->count->rule->summary($resolved->count->params, $weeks) : $resolved->count->rule->explain($resolved->count->params)],
            LeagueRules::MISSED_WEEK => [$name($resolved->missedWeek)],
            LeagueRules::SIDES => [$name($resolved->sides)],
            LeagueRules::TIE_BREAKS => array_map($name, $resolved->tieBreaks),
            LeagueRules::AWARDS => array_map($name, $resolved->awards),
        ];
    }

    /**
     * @return list<TranslatableMessage> one line per rule that decides the places
     */
    public function together(LeagueRules $rules, bool $withSides): array
    {
        $resolved = $this->leagueRulesResolver->resolve($rules);
        $explain = static fn (LeagueResolvedRule $rule): TranslatableMessage => $rule->rule->explain($rule->params);

        return [
            $explain($resolved->scoring),
            $explain($resolved->count),
            $explain($resolved->missedWeek),
            ...array_map($explain, $resolved->tieBreaks),
            ...$withSides ? [$explain($resolved->sides)] : [],
        ];
    }
}
