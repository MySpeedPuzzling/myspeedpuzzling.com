<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MyData;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\Export\ExportableCollection;
use SpeedPuzzling\Web\Results\MyData\MyDataPuzzleFacts;
use SpeedPuzzling\Web\Results\MyData\MyDataResultFacts;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFieldCountLine;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFieldFilterSetup;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterField;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterOption;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\MyDataCriteria;
use SpeedPuzzling\Web\Value\MyDataTab;
use SpeedPuzzling\Web\Value\OwnFieldCondition;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The filters above the tables of "My data" as pills (docs/design-system/filters.md). Every state is an address: a yes/no pill
 * is a link, a chosen one's × too. A filter that could take nothing away is not there, a chosen one always is.
 *
 * The own fields are the signed-in player's (OwnFieldFilterSetup) - the page is theirs alone.
 */
readonly final class MyDataFilterPills
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
        private EventsPageDates $dates,
    ) {
    }

    /**
     * @param list<int> $years the results' years
     * @param list<OwnFieldCountLine> $countLines the own fields' values there are to choose
     *
     * @return list<FilterPill>
     */
    public function onResults(MyDataCriteria $criteria, MyDataResultFacts $facts, array $years, OwnFieldFilterSetup $ownFields, array $countLines): array
    {
        if ($facts->total === 0) {
            return [];
        }

        return [
            ...$this->pieces($criteria),
            ...$this->type($criteria, $facts),
            ...$this->year($criteria, $years),
            ...$this->yesNo($criteria, 'first', 'first', $criteria->firstTryOnly, $facts->hasFirstTries),
            ...$this->yesNo($criteria, 'photo', 'photo', $criteria->withPhoto, $facts->hasPhotos),
            ...$this->yesNo($criteria, 'comment', 'comment', $criteria->withComment, $facts->hasComments),
            ...$this->yesNo($criteria, 'imported', 'import', $criteria->importedOnly, $facts->hasImported),
            ...$this->ownFields($criteria, $ownFields, $countLines),
        ];
    }

    /**
     * @param list<null|ExportableCollection> $collections in the library's order, null = the main one
     * @param list<OwnFieldCountLine> $countLines the own fields' values there are to choose
     *
     * @return list<FilterPill>
     */
    public function onPuzzles(MyDataCriteria $criteria, MyDataPuzzleFacts $facts, array $collections, OwnFieldFilterSetup $ownFields, array $countLines): array
    {
        if ($criteria->tab === MyDataTab::WishList) {
            return $facts->wishList === 0 ? [] : $this->pieces($criteria);
        }

        if ($facts->collectionItems === 0) {
            return [];
        }

        return [
            ...$this->collection($criteria, $collections),
            ...$this->pieces($criteria),
            ...$this->yesNo($criteria, 'comment', 'comment', $criteria->withComment, $facts->hasComments),
            ...$this->ownFields($criteria, $ownFields, $countLines),
        ];
    }

    /**
     * @return list<FilterPill>
     */
    private function pieces(MyDataCriteria $criteria): array
    {
        return [$criteria->pieces === null
            ? FilterPill::opens('pieces', 'pieces', 'puzzle_search.filters.pieces')
            : FilterPill::chosen('pieces', 'pieces', 'puzzle_search.chips.pieces', ['%pieces%' => $criteria->pieces->label()], removeUrl: $this->without($criteria, 'pieces'))];
    }

    /**
     * @return list<FilterPill>
     */
    private function type(MyDataCriteria $criteria, MyDataResultFacts $facts): array
    {
        if ($criteria->solvingType === null) {
            return $facts->solvingTypes > 1 ? [FilterPill::opens('type', 'team', 'my_data.filter.type')] : [];
        }

        $icon = match ($criteria->solvingType) {
            'solo' => 'one',
            'duo' => 'pair',
            default => 'team',
        };

        return [FilterPill::chosen('type', $icon, 'my_data.type.' . $criteria->solvingType, removeUrl: $this->without($criteria, 'type'))];
    }

    /**
     * @param list<int> $years
     *
     * @return list<FilterPill>
     */
    private function year(MyDataCriteria $criteria, array $years): array
    {
        if ($criteria->year === null) {
            return count($years) > 1 ? [FilterPill::opens('year', 'period', 'my_data.filter.year')] : [];
        }

        return [FilterPill::chosen('year', 'period', (string) $criteria->year, isName: true, removeUrl: $this->without($criteria, 'year'))];
    }

    /**
     * @param list<null|ExportableCollection> $collections
     *
     * @return list<FilterPill>
     */
    private function collection(MyDataCriteria $criteria, array $collections): array
    {
        if ($criteria->collectionId === null) {
            return count($collections) > 1 ? [FilterPill::opens('collection', 'list', 'my_data.filter.collection')] : [];
        }

        $label = $criteria->collectionParam() === MyDataCriteria::MAIN_COLLECTION ? 'my_data.main_collection' : 'my_data.filter.collection';
        $isName = false;

        foreach ($collections as $collection) {
            if ($collection !== null && $collection->collectionId === $criteria->collectionId) {
                $label = $collection->name;
                $isName = true;
            }
        }

        return [FilterPill::chosen('collection', 'list', $label, isName: $isName, removeUrl: $this->without($criteria, 'collection'))];
    }

    /**
     * @return list<FilterPill>
     */
    private function yesNo(MyDataCriteria $criteria, string $name, string $icon, bool $isOn, bool $hasSome): array
    {
        if ($isOn === false && $hasSome === false) {
            return [];
        }

        return [FilterPill::link($name, $icon, 'my_data.filter.' . $name, $isOn, $this->url($criteria->query([$name => $isOn ? null : 1])))];
    }

    /**
     * One pill per own field that filters, with the field's name in it: "How I got it: Bought, Swapped"
     *
     * @param list<OwnFieldCountLine> $countLines
     *
     * @return list<FilterPill>
     */
    private function ownFields(MyDataCriteria $criteria, OwnFieldFilterSetup $ownFields, array $countLines): array
    {
        $pills = [];

        foreach ($ownFields->filters as $field) {
            $condition = $criteria->ownFields->of($field->id());

            if ($condition !== null) {
                $pills[] = FilterPill::chosen(
                    'own',
                    'data',
                    $field->label . ': ' . $this->words($field, $condition),
                    isName: true,
                    value: $field->id(),
                    removeUrl: $this->url($criteria->ownFieldQuery($field->id(), null)),
                );
            }
        }

        if ($pills === [] && ($countLines !== [] || $ownFields->notCountable() !== [])) {
            return [FilterPill::opens('own', 'data', 'own_field_filter.heading')];
        }

        return $pills;
    }

    private function words(OwnFilterField $field, OwnFieldCondition $condition): string
    {
        if ($condition->tokens !== []) {
            return implode(', ', array_map(
                static fn (OwnFilterOption $option): string => $option->label,
                array_filter($field->options, static fn (OwnFilterOption $option): bool => $condition->has($option->token)),
            ));
        }

        if ($condition->presence !== null) {
            return $this->translator->trans($condition->presence === OwnFieldCondition::SET ? 'own_field_filter.filled' : 'own_field_filter.empty');
        }

        if ($condition->isDayRange()) {
            $from = $condition->from !== null ? new DateTimeImmutable($condition->from) : null;
            $to = $condition->to !== null ? new DateTimeImmutable($condition->to) : null;

            return match (true) {
                $from !== null && $to !== null => $this->dates->range($from, $to, 'yMMMd'),
                $from !== null => $this->translator->trans('filters.date_since', ['%date%' => $this->dates->format($from, 'yMMMd')]),
                $to !== null => $this->translator->trans('filters.date_until', ['%date%' => $this->dates->format($to, 'yMMMd')]),
                default => '',
            };
        }

        return match (true) {
            $condition->from === null => '≤ ' . $condition->to,
            $condition->to === null => '≥ ' . $condition->from,
            $condition->from === $condition->to => $condition->from,
            default => $condition->from . '–' . $condition->to,
        };
    }

    private function without(MyDataCriteria $criteria, string $name): string
    {
        return $this->url($criteria->query([$name => null]));
    }

    /**
     * @param array<string, string> $query
     */
    private function url(array $query): string
    {
        return $this->urlGenerator->generate('my_data', $query);
    }
}
