<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;

/**
 * One chosen strategy of a rule family (docs/features/leagues/README.md "Rules", J20): its key and its params, stored as
 * `{"key": "...", "params": {...}}`. The key is open - a strategy registered under it gives the meaning
 * (src/Services/Leagues/Rules/); a key no strategy knows is kept as it is and read as the family's default.
 */
final readonly class LeagueRuleChoice
{
    public const int KEY_MAX_LENGTH = 50;

    /**
     * @param array<string, mixed> $params
     */
    public function __construct(
        public string $key,
        public array $params = [],
    ) {
    }

    /**
     * @throws InvalidLeagueRules not a `{key, params}` object
     */
    public static function fromArray(mixed $data, string $field): self
    {
        if (!is_array($data) || !is_string($data['key'] ?? null) || $data['key'] === '' || strlen($data['key']) > self::KEY_MAX_LENGTH) {
            throw new InvalidLeagueRules($field, sprintf('%s names a rule by its key.', $field));
        }

        $params = $data['params'] ?? [];

        if (!is_array($params) || ($params !== [] && array_is_list($params))) {
            throw new InvalidLeagueRules($field, sprintf('The params of %s are an object.', $field));
        }

        /** @var array<string, mixed> $params */
        return new self($data['key'], $params);
    }

    /**
     * @return array{key: string, params: array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'params' => $this->params];
    }

    /**
     * @param array<string, mixed> $params
     */
    public function withParams(array $params): self
    {
        return new self($this->key, $params);
    }
}
