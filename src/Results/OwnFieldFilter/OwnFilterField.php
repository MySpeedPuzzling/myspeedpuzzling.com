<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OwnFieldFilter;

use SpeedPuzzling\Web\Results\CustomFieldOverview;
use SpeedPuzzling\Web\Value\CustomFieldType;
use SpeedPuzzling\Web\Value\OwnFieldCondition;

/**
 * One of the signed-in player's own fields as a filter (docs/features/own-field-filters.md "What filters how").
 */
readonly final class OwnFilterField
{
    /**
     * @param list<OwnFilterOption> $options the values to pick from, "not filled" last - empty for text, number, date
     */
    public function __construct(
        public CustomFieldOverview $field,
        public string $label,
        public array $options,
    ) {
    }

    public function id(): string
    {
        return $this->field->fieldId;
    }

    /**
     * Picked from a list of values, and counted per value.
     */
    public function isCountable(): bool
    {
        return in_array($this->field->type, [CustomFieldType::Choice, CustomFieldType::Tags, CustomFieldType::YesNo, CustomFieldType::Rating], true);
    }

    public function isRange(): bool
    {
        return in_array($this->field->type, [CustomFieldType::Number, CustomFieldType::Date], true);
    }

    public function isSortable(): bool
    {
        return in_array($this->field->type, [CustomFieldType::Number, CustomFieldType::Date, CustomFieldType::Rating], true);
    }

    public function option(string $token): null|OwnFilterOption
    {
        foreach ($this->options as $option) {
            if ($option->token === $token) {
                return $option;
            }
        }

        return null;
    }

    public function optionOfRaw(null|string $raw): null|OwnFilterOption
    {
        foreach ($this->options as $option) {
            if ($option->raw === $raw) {
                return $option;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function knownCodes(): array
    {
        return array_values(array_filter(
            array_map(static fn (OwnFilterOption $option): string => $option->token, $this->options),
            static fn (string $token): bool => str_starts_with($token, 'c'),
        ));
    }

    public function notFilledToken(): string
    {
        return OwnFieldCondition::NONE;
    }
}
