<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\FormType;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A count policy no form was written for (J20 proof) - one param of every kind the form builds.
 */
final readonly class MadeUpCountPolicy implements LeagueCountPolicy
{
    public const string KEY = 'zz_made_up';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.count.made_up';
    }

    public function nameKey(): string
    {
        return $this->translationPrefix() . '.name';
    }

    public function helpKey(): string
    {
        return $this->translationPrefix() . '.help';
    }

    public function paramsSchema(): array
    {
        return [
            LeagueRuleParam::int('laps', 3, 1, 9),
            LeagueRuleParam::bool('loud', false),
            LeagueRuleParam::choice('pace', 'calm', ['calm', 'brisk']),
            LeagueRuleParam::intList('marks', null, 0, 10, 5, nullable: true),
        ];
    }

    public function validate(array $params): array
    {
        return LeagueRuleParam::validateAll($this->paramsSchema(), $params, 'count');
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.count.made_up.name');
    }

    public function required(int $counted, int $counting, array $params): int
    {
        return $counting;
    }

    public function minWeeksToRank(array $params): int
    {
        return 0;
    }

    public function substituteNightCounts(array $params): bool
    {
        return true;
    }

    public function summary(array $params, int $counting): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.count.made_up.name');
    }

    public function describe(array $params, int $counting): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.count.made_up.name');
    }

    public function explainSeason(array $params, int $counting): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.count.made_up.name');
    }
}
