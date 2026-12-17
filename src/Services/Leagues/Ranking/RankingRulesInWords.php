<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\League\Ranking\RankingTogether;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * "How it works" of a ranking over time, in sentences - its public page, the settings and the JSON say the same. The
 * leagues' strategies speak of weeks and seasons, so a ranking has its own words for them under the same keys
 * (`league_ranking.rules.…`, RankingRulesInWordsTest holds every offered strategy to have them).
 */
readonly final class RankingRulesInWords
{
    public function __construct(
        private RankingRuleBook $ruleBook,
    ) {
    }

    /**
     * @return list<TranslatableMessage>
     */
    public function of(RankingRules $rules): array
    {
        $resolved = $this->ruleBook->resolve($rules);
        $bestN = $resolved->bestN();
        $needed = $resolved->eventsNeeded();
        $sentences = [
            new TranslatableMessage('league_ranking.how.which'),
            self::inRankingWords($resolved->scoring->rule, $resolved->scoring->params),
            $resolved->period->rule->explain($resolved->period->params),
        ];

        $sentences[] = match (true) {
            $bestN === null && $resolved->together === RankingTogether::Sum => new TranslatableMessage('league_ranking.how.all_sum'),
            $bestN === null => new TranslatableMessage('league_ranking.how.all_average'),
            $resolved->together === RankingTogether::Sum => new TranslatableMessage('league_ranking.how.best_sum', ['%count%' => $bestN]),
            default => new TranslatableMessage('league_ranking.how.best_average', ['%count%' => $bestN]),
        };

        if ($needed > 1) {
            $sentences[] = new TranslatableMessage('league_ranking.how.needed', ['%count%' => $needed]);
        }

        $sentences[] = new TranslatableMessage('league_ranking.how.not_msp_rating');

        return $sentences;
    }

    /**
     * The rules at a glance, above the table.
     *
     * @return list<TranslatableMessage>
     */
    public function short(RankingRules $rules): array
    {
        $resolved = $this->ruleBook->resolve($rules);
        $bestN = $resolved->bestN();
        $needed = $resolved->eventsNeeded();

        return [
            $resolved->period->rule->explain($resolved->period->params),
            $bestN === null ? new TranslatableMessage('league_ranking.short.all') : new TranslatableMessage('league_ranking.short.best', ['%count%' => $bestN]),
            ...$needed > 1 ? [new TranslatableMessage('league_ranking.short.needed', ['%count%' => $needed])] : [],
        ];
    }

    /**
     * The name of a strategy in the words of a ranking.
     */
    public static function nameKey(LeagueRule $rule): string
    {
        return self::rankingKey($rule->nameKey());
    }

    public static function helpKey(LeagueRule $rule): string
    {
        return self::rankingKey($rule->helpKey());
    }

    public static function rankingKey(string $key): string
    {
        return (string) preg_replace('/^league\.rules\./', 'league_ranking.rules.', $key);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function inRankingWords(LeagueRule $rule, array $params): TranslatableMessage
    {
        $message = $rule->explain($params);

        return new TranslatableMessage(self::rankingKey($message->getMessage()), $message->getParameters());
    }
}
