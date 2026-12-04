<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Exceptions\UnknownLeagueRule;

/**
 * The strategies of one rule family by key (J20) - one subclass per family, filled from the family's tag.
 *
 * @template T of LeagueRule
 */
abstract readonly class LeagueRuleRegistry
{
    /**
     * @var array<string, T>
     */
    private array $rules;

    /**
     * @param iterable<T> $rules
     */
    public function __construct(iterable $rules)
    {
        $byKey = [];

        foreach ($rules as $rule) {
            $byKey[$rule->key()] = $rule;
        }

        ksort($byKey);
        $this->rules = $byKey;
    }

    abstract public function family(): string;

    /**
     * @return T
     *
     * @throws UnknownLeagueRule
     */
    public function get(string $key): LeagueRule
    {
        return $this->rules[$key] ?? throw new UnknownLeagueRule($this->family(), $key);
    }

    public function has(string $key): bool
    {
        return isset($this->rules[$key]);
    }

    /**
     * @return list<T> sorted by key
     */
    public function all(): array
    {
        return array_values($this->rules);
    }
}
