<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;

/**
 * The filters by the player's own fields (docs/features/own-field-filters.md): `f[<field id>]=<spec>`, a condition
 * per field (OwnFieldCondition), AND between fields. Syntax only - which fields the player has and which codes are
 * their values is OwnFieldFilterSetup's (`normalised()`), so a crafted or outdated address falls back to fewer
 * filters, never an error.
 */
readonly final class OwnFieldFilter
{
    public const string PARAM = 'f';
    public const int MAX_FIELDS = 20;

    /**
     * @param array<string, OwnFieldCondition> $conditions field id (lower case) => its condition
     */
    public function __construct(
        public array $conditions = [],
    ) {
    }

    public static function fromUserInput(mixed $param): self
    {
        if (is_array($param) === false) {
            return new self();
        }

        $conditions = [];

        foreach ($param as $fieldId => $input) {
            if (is_string($fieldId) === false || Uuid::isValid($fieldId) === false || count($conditions) >= self::MAX_FIELDS) {
                continue;
            }

            $condition = OwnFieldCondition::fromInput($input);

            if ($condition !== null) {
                $conditions[strtolower($fieldId)] = $condition;
            }
        }

        return new self($conditions);
    }

    public function isEmpty(): bool
    {
        return $this->conditions === [];
    }

    public function of(string $fieldId): null|OwnFieldCondition
    {
        return $this->conditions[$fieldId] ?? null;
    }

    public function with(string $fieldId, null|OwnFieldCondition $condition): self
    {
        $conditions = $this->conditions;
        unset($conditions[$fieldId]);

        if ($condition !== null) {
            $conditions[$fieldId] = $condition;
        }

        return new self($conditions);
    }

    /**
     * field id => spec - what a Live component keeps as its prop.
     *
     * @return array<string, string>
     */
    public function specs(): array
    {
        return array_map(static fn (OwnFieldCondition $condition): string => $condition->spec(), $this->conditions);
    }

    /**
     * The same filter with a chip tapped: the value added to the field's filter, or taken away.
     */
    public function toggled(string $fieldId, string $token): self
    {
        $fieldId = strtolower($fieldId);

        return $this->with($fieldId, OwnFieldCondition::toggled($this->of($fieldId), $token));
    }

    /**
     * The query parameters, flat: `f[<field id>]` => spec - what `path()` writes as `f%5B…%5D=…`.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        $query = [];

        foreach ($this->conditions as $fieldId => $condition) {
            $query[self::key($fieldId)] = $condition->spec();
        }

        return $query;
    }

    public static function key(string $fieldId): string
    {
        return self::PARAM . '[' . $fieldId . ']';
    }
}
