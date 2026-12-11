<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OwnFieldFilter;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetCollectionItemCustomValues;
use SpeedPuzzling\Web\Query\GetCustomFields;
use SpeedPuzzling\Web\Query\GetCustomValues;
use SpeedPuzzling\Web\Results\CustomFieldOverview;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFieldFilterSetup;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterField;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterOption;
use SpeedPuzzling\Web\Services\CustomFields\CustomFieldLabels;
use SpeedPuzzling\Web\Services\CustomFields\CustomValuesWriteFailure;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CustomFieldType;
use SpeedPuzzling\Web\Value\OwnFieldCondition;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The signed-in player's own fields of one place as filters, with the values each can be filtered by
 * (docs/features/own-field-filters.md "What filters how").
 *
 * **Whose: the signed-in player's, resolved here** - there is no player id to pass, so a shared page (the profile,
 * the statistics) can not hand in the profile owner's. A guest gets nothing.
 *
 * One statement for the fields, one more for the picked values when the player has a "one of a list" or tags field.
 * Reading never fails a page: anything going wrong is no filter.
 */
readonly final class OwnFieldFilterOptions
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetCustomFields $getCustomFields,
        private GetCustomValues $getCustomValues,
        private GetCollectionItemCustomValues $getCollectionItemCustomValues,
        private OwnFieldCodes $codes,
        private CustomFieldLabels $labels,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    public function onResultsOfSignedInViewer(): OwnFieldFilterSetup
    {
        return $this->read(
            static fn (CustomFieldOverview $field): bool => $field->isUsableOnResults(),
            fn (array $fieldIds, string $viewerId): array => $this->getCustomValues->pickedValuesOfViewer($fieldIds, $viewerId),
        );
    }

    public function onCollectionItemsOfSignedInViewer(): OwnFieldFilterSetup
    {
        return $this->read(
            static fn (CustomFieldOverview $field): bool => $field->isUsableOnCollectionItems(),
            fn (array $fieldIds, string $viewerId): array => $this->getCollectionItemCustomValues->pickedValuesOfViewer($fieldIds, $viewerId),
        );
    }

    /**
     * @param callable(CustomFieldOverview): bool $inUse
     * @param callable(list<string>, string): list<array{field_id: string, value: string, label: string, n: int}> $pickedValues
     */
    private function read(callable $inUse, callable $pickedValues): OwnFieldFilterSetup
    {
        try {
            $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

            if ($viewerId === null) {
                return new OwnFieldFilterSetup();
            }

            $fields = array_values(array_filter($this->getCustomFields->ofPlayer($viewerId), $inUse));

            if ($fields === []) {
                return new OwnFieldFilterSetup();
            }

            $picked = [];
            $listed = array_values(array_map(
                static fn (CustomFieldOverview $field): string => $field->fieldId,
                array_filter($fields, static fn (CustomFieldOverview $field): bool => in_array($field->type, [CustomFieldType::Choice, CustomFieldType::Tags], true)),
            ));

            if ($listed !== []) {
                foreach ($pickedValues($listed, $viewerId) as $row) {
                    $picked[$row['field_id']][] = $row;
                }
            }

            $filters = [];

            foreach ($fields as $field) {
                $filters[$field->fieldId] = new OwnFilterField($field, $this->labels->label($field), $this->options($field, $picked[$field->fieldId] ?? []));
            }

            return new OwnFieldFilterSetup($fields, $filters);
        } catch (\Throwable $exception) {
            // These statements read the values: a driver's message could quote one
            $this->logger->warning('Own fields could not be loaded as filters - the page is shown without them', [
                'exception' => CustomValuesWriteFailure::ofReadWithoutValues($exception),
            ]);

            return new OwnFieldFilterSetup();
        }
    }

    /**
     * @param list<array{field_id: string, value: string, label: string, n: int}> $picked
     * @return list<OwnFilterOption>
     */
    private function options(CustomFieldOverview $field, array $picked): array
    {
        $notFilled = new OwnFilterOption(
            OwnFieldCondition::NONE,
            $this->translator->trans($field->type === CustomFieldType::Rating ? 'own_field_filter.not_rated' : 'own_field_filter.not_filled'),
            null,
        );

        return match ($field->type) {
            CustomFieldType::YesNo => [
                new OwnFilterOption(OwnFieldCondition::YES, $this->translator->trans('my_fields.value.yes'), 'true'),
                new OwnFilterOption(OwnFieldCondition::NO, $this->translator->trans('my_fields.value.no'), 'false'),
                $notFilled,
            ],
            CustomFieldType::Rating => [
                ...array_map(
                    // "5 ★" - short enough for a chip with its count after it
                    static fn (int $stars): OwnFilterOption => new OwnFilterOption((string) $stars, $stars . ' ★', (string) $stars),
                    [5, 4, 3, 2, 1],
                ),
                $notFilled,
            ],
            CustomFieldType::Choice => [...$this->choiceOptions($field, $picked), $notFilled],
            CustomFieldType::Tags => [
                ...array_map(
                    fn (array $row): OwnFilterOption => new OwnFilterOption($this->codes->code($field->fieldId, $row['value']), $row['label'], $row['value']),
                    $picked,
                ),
                $notFilled,
            ],
            default => [],
        };
    }

    /**
     * The field's choices in its order, then the values still on rows from a choice taken away since.
     *
     * @param list<array{field_id: string, value: string, label: string, n: int}> $picked
     * @return list<OwnFilterOption>
     */
    private function choiceOptions(CustomFieldOverview $field, array $picked): array
    {
        $values = $field->choices;
        $removed = array_values(array_diff(array_column($picked, 'value'), $values));
        sort($removed);

        return array_map(
            fn (string $value): OwnFilterOption => new OwnFilterOption($this->codes->code($field->fieldId, $value), $this->labels->choiceLabel($field, $value), $value),
            [...$values, ...$removed],
        );
    }
}
