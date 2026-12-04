<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Value\League\LeagueRuleParam;

/**
 * The parts every strategy spells the same way (J20): its name and help under its translation prefix, and its params
 * validated against its own schema under its family's field (`<family>.<param>` in a refusal). The using class
 * implements one family interface (its FAMILY constant) and translationPrefix() / paramsSchema().
 */
trait LeagueRuleBasics
{
    public function nameKey(): string
    {
        return $this->translationPrefix() . '.name';
    }

    public function helpKey(): string
    {
        return $this->translationPrefix() . '.help';
    }

    /**
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     */
    public function validate(array $params): array
    {
        return LeagueRuleParam::validateAll($this->paramsSchema(), $params, static::FAMILY);
    }

    /**
     * An int param as validated (its default when missing or not an int).
     *
     * @param array<string, mixed> $params
     */
    private static function intParam(array $params, string $name, int $default): int
    {
        $value = $params[$name] ?? null;

        return is_int($value) ? $value : $default;
    }
}
