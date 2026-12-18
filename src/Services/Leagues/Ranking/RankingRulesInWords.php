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
     * @param bool $brought whether points the organiser brought are seen in it - they are explained then too
     * @param bool $results whether points of published results are; a ranking without any lines speaks by its rules
     *
     * @return list<TranslatableMessage>
     */
    public function of(RankingRules $rules, bool $brought = false, bool $results = true): array
    {
        $resolved = $this->ruleBook->resolve($rules);
        $words = $resolved->words();
        $bestN = $resolved->bestN();
        $needed = $resolved->eventsNeeded();
        $sentences = [];

        if ($resolved->scoringMode() === null) {
            $sentences[] = self::inRankingWords($resolved->scoring->rule, $resolved->scoring->params);
        } elseif ($results || $brought === false) {
            $sentences = [
                new TranslatableMessage('league_ranking.how.which'),
                self::inRankingWords($resolved->scoring->rule, $resolved->scoring->params),
                new TranslatableMessage('league_ranking.how.event_' . $resolved->eventCounts->value),
            ];

            if ($brought) {
                $sentences[] = new TranslatableMessage('league_ranking.how.given_too');
            }
        } else {
            $sentences[] = new TranslatableMessage('league_ranking.how.given');
        }

        $sentences[] = $resolved->period->rule->explain($resolved->period->params);
        $sentences[] = match (true) {
            $bestN === null && $resolved->together === RankingTogether::Sum => new TranslatableMessage($words . 'how.all_sum'),
            $bestN === null => new TranslatableMessage($words . 'how.all_average'),
            $resolved->together === RankingTogether::Sum => new TranslatableMessage($words . 'how.best_sum', ['%count%' => $bestN]),
            default => new TranslatableMessage($words . 'how.best_average', ['%count%' => $bestN]),
        };

        if ($needed > 1) {
            $sentences[] = new TranslatableMessage($words . 'how.needed', ['%count%' => $needed]);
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
        $words = $resolved->words();
        $bestN = $resolved->bestN();
        $needed = $resolved->eventsNeeded();

        return [
            $resolved->period->rule->explain($resolved->period->params),
            $bestN === null ? new TranslatableMessage($words . 'short.all') : new TranslatableMessage($words . 'short.best', ['%count%' => $bestN]),
            ...$needed > 1 ? [new TranslatableMessage($words . 'short.needed', ['%count%' => $needed])] : [],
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
