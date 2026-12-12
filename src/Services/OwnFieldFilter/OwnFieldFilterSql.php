<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OwnFieldFilter;

use Doctrine\DBAL\ArrayParameterType;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFieldFilterSetup;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterField;
use SpeedPuzzling\Web\Value\CustomFieldType;
use SpeedPuzzling\Web\Value\OwnFieldCondition;
use SpeedPuzzling\Web\Value\OwnFieldFilter;

/**
 * The SQL of the filters by own fields (docs/features/own-field-filters.md) - the one place that says what a
 * condition means, for every page that filters by them, and the only one that names the storage for it: the row
 * queries that use it (My data's) paste in the join and conditions it hands them and never name the values
 * themselves (CustomValuesCoverageTest). Pure: it runs nothing. Field ids and values are bound as parameters
 * (`ownf…`), never written into the SQL.
 *
 * - on results: the signed-in player's own values row of each result - joined on `player_id = :playerId`, the
 *   statement's player, who is the signed-in one (a pair partner's row is never joined);
 * - on collection items: the column of the item, whose `player_id = :playerId` the statement already asks.
 *
 * "Not filled" is `(cv -> field) IS NULL` - true for a row without a values row (the LEFT JOIN gives NULL), a NULL
 * column and a values row without the field alike.
 */
readonly final class OwnFieldFilterSql
{
    /**
     * @param array<string, string> $conditions field id => condition (SQL)
     * @param array<string, string> $keys field id => the name of the parameter holding it
     * @param array<string, mixed> $parameters
     * @param array<string, ArrayParameterType> $types
     */
    private function __construct(
        public string $cv,
        public string $join,
        public array $conditions,
        public array $keys,
        public array $parameters,
        public array $types,
        public null|string $orderBy,
    ) {
    }

    /**
     * For a statement over results aliased `pst` whose player is `:playerId` (the signed-in player).
     */
    public static function onResults(OwnFieldFilter $filter, OwnFieldFilterSetup $setup, null|string $sortFieldId): self
    {
        return self::compile(
            $filter,
            $setup,
            $sortFieldId,
            'own_values.custom_values',
            'LEFT JOIN solving_time_custom_values own_values ON own_values.solving_time_id = pst.id AND own_values.player_id = :playerId',
        );
    }

    /**
     * For a statement over the collection items aliased `item` of `:playerId` (the signed-in player).
     */
    public static function onCollectionItems(OwnFieldFilter $filter, OwnFieldFilterSetup $setup, null|string $sortFieldId): self
    {
        return self::compile($filter, $setup, $sortFieldId, 'item.custom_values', '');
    }

    private static function compile(OwnFieldFilter $filter, OwnFieldFilterSetup $setup, null|string $sortFieldId, string $cv, string $join): self
    {
        $conditions = [];
        $keys = [];
        $parameters = [];
        $types = [];
        $index = 0;

        foreach ($filter->conditions as $fieldId => $condition) {
            $field = $setup->filter($fieldId);

            if ($field === null) {
                continue;
            }

            $key = 'ownf' . $index . 'k';
            $parameters[$key] = $fieldId;
            $sql = self::condition($field, $condition, $cv, ':' . $key, 'ownf' . $index, $parameters, $types);

            if ($sql !== null) {
                $conditions[$fieldId] = $sql;
                $keys[$fieldId] = $key;
                $index++;
            } else {
                unset($parameters[$key]);
            }
        }

        $orderBy = null;
        $sortField = $setup->sortField($sortFieldId);

        if ($sortField !== null) {
            $parameters['ownfsort'] = $sortField->id();
            $orderBy = $sortField->field->type === CustomFieldType::Date
                ? "CASE WHEN jsonb_typeof({$cv} -> :ownfsort) = 'string' THEN {$cv} ->> :ownfsort END"
                : "CASE WHEN jsonb_typeof({$cv} -> :ownfsort) = 'number' THEN ({$cv} -> :ownfsort)::numeric END";
        }

        return new self($cv, $join, $conditions, $keys, $parameters, $types, $orderBy);
    }

    /**
     * Whether the statement needs the values at all.
     */
    public function isUsed(): bool
    {
        return $this->conditions !== [] || $this->orderBy !== null;
    }

    /**
     * @return list<string>
     */
    public function where(): array
    {
        return array_values($this->conditions);
    }

    /**
     * The counts per value of the given fields over the rows of `$fromAndWhere` (with `join` in it) - already narrowed
     * by every filter but the own fields'. A field's values are counted over the rows that fail
     * no OTHER field's filter (facet counts: with "Traded" chosen, "Bought" still says how many there are).
     *
     * @param list<OwnFilterField> $fields the countable fields
     * @return array{sql: string, parameters: array<string, mixed>, types: array<string, ArrayParameterType>}
     */
    public function countsOver(string $with, string $fromAndWhere, array $fields): array
    {
        $parameters = $this->withoutSort();
        $failing = [];

        foreach ($this->conditions as $fieldId => $condition) {
            $key = $this->keys[$fieldId];
            $failing[] = "CASE WHEN ({$condition}) THEN NULL ELSE CAST(:{$key} AS text) END";
        }

        $failingArray = $failing === [] ? 'ARRAY[]::text[]' : 'ARRAY_REMOVE(ARRAY[' . implode(', ', $failing) . ']::text[], NULL)';

        $counted = [];

        foreach ($fields as $index => $field) {
            $parameters['ownfc' . $index] = $field->id();
            $counted[] = "(CAST(:ownfc{$index} AS text))";
        }

        $countedFields = implode(', ', $counted);
        $cv = $this->cv;

        $sql = <<<SQL
WITH {$with}{$this->comma($with)} own_base AS (
    SELECT {$cv} AS cv, {$failingArray} AS failing
    {$fromAndWhere}
)
SELECT counted_field.field_id, counted.value, COUNT(*) AS n
FROM own_base
CROSS JOIN (VALUES {$countedFields}) AS counted_field(field_id)
CROSS JOIN LATERAL (
    SELECT CASE
        WHEN jsonb_typeof(own_base.cv -> counted_field.field_id) = 'array' THEN lower(own_tag.t)
        ELSE own_base.cv ->> counted_field.field_id
    END AS value
    FROM (VALUES (1)) AS one_row(x)
    LEFT JOIN LATERAL jsonb_array_elements_text(
        CASE WHEN jsonb_typeof(own_base.cv -> counted_field.field_id) = 'array' THEN own_base.cv -> counted_field.field_id ELSE '[]'::jsonb END
    ) AS own_tag(t) ON true
) AS counted
WHERE cardinality(own_base.failing) = 0 OR own_base.failing = ARRAY[counted_field.field_id]
GROUP BY counted_field.field_id, counted.value
SQL;

        return ['sql' => $sql, 'parameters' => $parameters, 'types' => $this->types];
    }

    /**
     * The counting statement's rows as field id => raw value ('' = not filled) => rows.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, int>>
     */
    public static function countsOf(array $rows): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $fieldId = $row['field_id'] ?? null;
            $value = $row['value'] ?? null;
            $n = $row['n'] ?? 0;

            if (is_string($fieldId) && (is_string($value) || $value === null) && (is_int($n) || is_string($n))) {
                $counts[$fieldId][$value ?? ''] = ($counts[$fieldId][$value ?? ''] ?? 0) + (int) $n;
            }
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    private function withoutSort(): array
    {
        $parameters = $this->parameters;
        unset($parameters['ownfsort']);

        return $parameters;
    }

    private function comma(string $with): string
    {
        return $with === '' ? '' : ',';
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, ArrayParameterType> $types
     */
    private static function condition(OwnFilterField $field, OwnFieldCondition $condition, string $cv, string $key, string $prefix, array &$parameters, array &$types): null|string
    {
        $value = "({$cv} -> {$key})";

        if ($condition->presence === OwnFieldCondition::SET) {
            return "{$value} IS NOT NULL";
        }

        if ($condition->presence === OwnFieldCondition::NONE) {
            return "{$value} IS NULL";
        }

        if ($condition->isRange()) {
            $type = $field->field->type === CustomFieldType::Date ? 'string' : 'number';
            // The cast only under CASE: Postgres does not promise to test the type first in an AND
            $compared = $type === 'string' ? "({$cv} ->> {$key})" : "(CASE WHEN jsonb_typeof({$cv} -> {$key}) = 'number' THEN ({$cv} -> {$key})::numeric END)";
            $parts = ["jsonb_typeof({$cv} -> {$key}) = '{$type}'"];

            if ($condition->from !== null) {
                $parameters[$prefix . 'from'] = $condition->from;
                $parts[] = $type === 'string' ? "{$compared} >= :{$prefix}from" : "{$compared} >= CAST(:{$prefix}from AS numeric)";
            }

            if ($condition->to !== null) {
                $parameters[$prefix . 'to'] = $condition->to;
                $parts[] = $type === 'string' ? "{$compared} <= :{$prefix}to" : "{$compared} <= CAST(:{$prefix}to AS numeric)";
            }

            return '(' . implode(' AND ', $parts) . ')';
        }

        $raw = [];
        $notFilled = false;

        foreach ($condition->tokens as $token) {
            $option = $field->option($token);

            if ($option === null) {
                continue;
            }

            if ($option->raw === null) {
                $notFilled = true;
            } else {
                $raw[] = $option->raw;
            }
        }

        $parts = [];

        if ($raw !== []) {
            $parameters[$prefix . 'v'] = $raw;
            $types[$prefix . 'v'] = ArrayParameterType::STRING;

            $parts[] = $field->field->type === CustomFieldType::Tags
                ? "EXISTS (SELECT 1 FROM jsonb_array_elements_text(CASE WHEN jsonb_typeof({$value}) = 'array' THEN {$value} ELSE '[]'::jsonb END) AS own_tag(t) WHERE lower(own_tag.t) IN (:{$prefix}v))"
                : "({$cv} ->> {$key}) IN (:{$prefix}v)";
        }

        if ($notFilled) {
            $parts[] = "{$value} IS NULL";
        }

        return $parts === [] ? null : '(' . implode(' OR ', $parts) . ')';
    }
}
