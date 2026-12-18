<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRuleBook;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEventCounts;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\League\Ranking\RankingTogether;

final class RankingSettingsFormData
{
    public null|string $name = null;
    public null|string $slug = null;
    public null|string $description = null;
    public null|string $home = null;
    public null|string $scoring = null;

    /** @var array<string, array<string, mixed>> strategy key => its params */
    public array $scoringParams = [];

    public null|string $period = null;

    /** @var array<string, array<string, mixed>> */
    public array $periodParams = [];

    public null|int $best = null;
    public null|int $needed = null;
    public null|RankingTogether $together = null;
    public null|RankingEventCounts $eventCounts = null;

    /** @var list<string> the rounds that count */
    public array $rounds = [];

    public static function fromRules(RankingRules $rules, RankingRuleBook $ruleBook): self
    {
        $data = new self();
        $resolved = $ruleBook->resolve($rules);

        foreach ($ruleBook->scorings() as $key => $rule) {
            $data->scoringParams[$key] = $key === $resolved->scoring->rule->key() ? $resolved->scoring->params : $rule->validate([]);
        }

        foreach ($ruleBook->periods() as $key => $rule) {
            $data->periodParams[$key] = $key === $resolved->period->rule->key() ? $resolved->period->params : $rule->validate([]);
        }

        $data->scoring = $resolved->scoring->rule->key();
        $data->period = $resolved->period->rule->key();
        $data->best = $resolved->bestN();
        $data->needed = max(1, $resolved->eventsNeeded());
        $data->together = $resolved->together;
        $data->eventCounts = $resolved->eventCounts;

        return $data;
    }

    public function rules(): RankingRules
    {
        $needed = $this->needed ?? 1;

        return new RankingRules(
            scoring: new LeagueRuleChoice($this->scoring ?? RankingRules::DEFAULT_SCORING, $this->scoringParams[$this->scoring ?? ''] ?? []),
            period: new LeagueRuleChoice($this->period ?? RankingRules::DEFAULT_PERIOD, $this->periodParams[$this->period ?? ''] ?? []),
            count: new LeagueRuleChoice(RankingRules::DEFAULT_COUNT, ['n' => $this->best, 'dropTiming' => BestNCountPolicy::EVERY_WEEK, 'minWeeks' => $needed > 1 ? $needed : 0]),
            together: $this->together ?? RankingTogether::Sum,
            eventCounts: $this->eventCounts ?? RankingEventCounts::Once,
        );
    }
}
