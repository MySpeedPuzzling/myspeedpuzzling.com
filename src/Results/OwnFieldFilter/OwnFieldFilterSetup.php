<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OwnFieldFilter;

use SpeedPuzzling\Web\Results\CustomFieldOverview;
use SpeedPuzzling\Web\Value\OwnFieldCondition;
use SpeedPuzzling\Web\Value\OwnFieldFilter;

/**
 * The signed-in player's own fields of one place (results / collection puzzles) as filters, with the values each can
 * be filtered by (docs/features/own-field-filters.md). Built by OwnFieldFilterOptions for the signed-in player only.
 */
readonly final class OwnFieldFilterSetup
{
    /**
     * @param list<CustomFieldOverview> $fields the fields in use for the place, in the player's order
     * @param array<string, OwnFilterField> $filters field id => the field as a filter, in the same order
     */
    public function __construct(
        public array $fields = [],
        public array $filters = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->filters === [];
    }

    public function filter(string $fieldId): null|OwnFilterField
    {
        return $this->filters[$fieldId] ?? null;
    }

    /**
     * What of an address this player's fields can take: a condition of a field they do not have (here), a token
     * that is none of their values or a range of the wrong kind is dropped - the address is the state, never an error.
     */
    public function normalised(OwnFieldFilter $filter): OwnFieldFilter
    {
        $conditions = [];

        foreach ($this->filters as $fieldId => $field) {
            $condition = $filter->of($fieldId)?->fits($field->field->type, $field->knownCodes());

            if ($condition !== null) {
                $conditions[$fieldId] = $condition;
            }
        }

        return new OwnFieldFilter($conditions);
    }

    /**
     * The field a sort by own field names, when it is one that sorts.
     */
    public function sortField(null|string $fieldId): null|OwnFilterField
    {
        $field = $fieldId !== null ? $this->filter($fieldId) : null;

        return $field !== null && $field->isSortable() ? $field : null;
    }

    /**
     * @return list<OwnFilterField>
     */
    public function countable(): array
    {
        return array_values(array_filter($this->filters, static fn (OwnFilterField $field): bool => $field->isCountable()));
    }

    /**
     * @return list<OwnFilterField>
     */
    public function notCountable(): array
    {
        return array_values(array_filter($this->filters, static fn (OwnFilterField $field): bool => $field->isCountable() === false));
    }

    /**
     * @return list<OwnFilterField>
     */
    public function sortable(): array
    {
        return array_values(array_filter($this->filters, static fn (OwnFilterField $field): bool => $field->isSortable()));
    }

    /**
     * The count lines from what the counting statement returned.
     *
     * @param array<string, array<string, int>> $counts field id => raw value ('' = not filled) => rows
     * @return list<OwnFieldCountLine>
     */
    public function countLines(array $counts, OwnFieldFilter $filter): array
    {
        $lines = [];

        foreach ($this->countable() as $field) {
            $condition = $filter->of($field->id());
            $chips = [];

            foreach ($field->options as $option) {
                $count = $counts[$field->id()][$option->raw ?? ''] ?? 0;
                $active = $condition?->has($option->token) ?? false;

                if ($count === 0 && $active === false) {
                    continue;
                }

                $chips[] = ['token' => $option->token, 'label' => $option->label, 'count' => $count, 'active' => $active];
            }

            $filled = array_filter($chips, static fn (array $chip): bool => $chip['token'] !== OwnFieldCondition::NONE);

            // A field nothing of the shown rows is filled in says nothing - unless it is a filter right now
            if ($filled !== [] || $condition !== null) {
                $lines[] = new OwnFieldCountLine($field, $chips);
            }
        }

        return $lines;
    }
}
