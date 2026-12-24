<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Closure;

/**
 * The filters above the puzzle picker as pills (templates/filters/_bar.html.twig): what is chosen, each with the address
 * without it, and one pill for every filter the viewer can still set. A pill opens its part of the sheet
 * (templates/puzzle_picker/_filters.html.twig), whose form sends all of them at once.
 */
final readonly class PuzzlePickerFilterPills
{
    /** The part of the sheet a chosen filter stands in, where it is not called like the filter */
    private const array PARTS = [
        'collection' => 'collections',
        'predicted_max' => 'budget',
    ];

    private const array ICONS = [
        'source' => 'list',
        'collections' => 'list',
        'lent' => 'box',
        'pieces' => 'pieces',
        'brand' => 'brand',
        'solved' => 'solved',
        'since' => 'period',
        'my_time' => 'best',
        'community' => 'team',
        'budget' => 'time',
        'difficulty' => 'difficulty',
        'gap' => 'compare',
        'order' => 'compare',
    ];

    /**
     * @param array<string, string> $brandNames by manufacturer id
     * @param array<string, string> $collectionNames by collection id
     * @param Closure(array<string, mixed>): string $address of the page with these query parameters
     *
     * @return list<FilterPill>
     */
    public static function of(PuzzlePickerCriteria $criteria, array $brandNames, array $collectionNames, Closure $address): array
    {
        $pills = [];
        $chosen = [];

        foreach ($criteria->activeFilters() as $filter) {
            // What people bring to an event is the line above the row, not a filter to take off
            if ($filter->type === 'event_collection') {
                continue;
            }

            $part = self::PARTS[$filter->type] ?? $filter->type;
            $name = match ($filter->type) {
                'brand' => $brandNames[(string) $filter->value] ?? null,
                'collection' => $collectionNames[(string) $filter->value] ?? null,
                default => null,
            };

            $chosen[$part] = true;
            $pills[] = FilterPill::chosen(
                $part,
                self::ICONS[$part],
                $name ?? $filter->translationKey,
                array_map(strval(...), $filter->translationParameters),
                isName: $name !== null,
                value: str_contains($filter->key, ':') ? substr($filter->key, strpos($filter->key, ':') + 1) : null,
                level: $filter->type === 'difficulty' ? DifficultyTier::from((int) $filter->value)->icon() : null,
                removeUrl: $address($filter->queryParametersWithoutThis),
            );
        }

        foreach (self::openable($criteria) as $part => $label) {
            if (!isset($chosen[$part])) {
                $pills[] = FilterPill::opens($part, self::ICONS[$part], $label);
            }
        }

        return $pills;
    }

    /**
     * @return array<string, string> part of the sheet => translation key
     */
    private static function openable(PuzzlePickerCriteria $criteria): array
    {
        $own = $criteria->isAuthenticated;
        $shelf = $own && $criteria->eventCollectionId === null;

        return array_filter([
            // Collections picked are the shelf: the pill beside them would say the same twice
            'source' => $shelf && $criteria->collectionIds === [] ? 'puzzle_picker.filters.source.label' : null,
            'pieces' => 'puzzle_picker.filters.pieces.label',
            'brand' => 'puzzle_picker.filters.brand.label',
            'collections' => $shelf && $criteria->insightsAllowed ? 'puzzle_picker.filters.source.collections_label' : null,
            'budget' => 'puzzle_picker.filters.budget.label',
            'difficulty' => $criteria->insightsAllowed ? 'puzzle_intelligence.difficulty.filter_label' : null,
            'solved' => $own ? 'puzzle_picker.filters.solved.label' : null,
            'since' => $own ? 'puzzle_picker.filters.since.toggle' : null,
            'my_time' => $own ? 'puzzle_picker.filters.my_time.label' : null,
            'community' => 'puzzle_picker.filters.community.label',
            'gap' => $criteria->predictionsAllowed ? 'puzzle_picker.filters.insights.gap.label' : null,
        ]);
    }
}
