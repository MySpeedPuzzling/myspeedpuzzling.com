<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\ListChoices;
use SpeedPuzzling\Web\Value\OfferRowValues;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * For a list filtered in the browser (templates/filters/_list.html.twig): what it can be filtered by, and its pills. The
 * script draws a chosen one from a `<template>`, so every state a filter can have is a pill of its own here. A `%filter%`
 * (`%min%`, `%max%`) in its words is what the script fills in: a brand, an artist, a number of pieces.
 */
final class ListFilterTwigExtension extends AbstractExtension
{
    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('list_choices', ListChoices::of(...)),
            new TwigFunction('offer_row_values', OfferRowValues::of(...)),
            new TwigFunction('list_filter_opens', FilterPill::opens(...)),
            new TwigFunction('list_filter_choices', self::choices(...)),
            new TwigFunction('list_filter_switch', self::yesOrNo(...)),
            new TwigFunction('list_filter_states', self::states(...)),
            new TwigFunction('list_filter_choice', self::choice(...)),
            new TwigFunction('list_filter_country', self::country(...)),
        ];
    }

    public static function yesOrNo(string $key, string $icon, string $label, bool $isOn, null|int $count = null): FilterPill
    {
        return new FilterPill($key, $icon, $label, $isOn, count: $count);
    }

    /**
     * One of a few, nothing chosen yet. Its words and the choices' are translated already: there can be a name in them
     */
    public static function choices(string $key, string $icon, string $words): FilterPill
    {
        return new FilterPill($key, $icon, $words, isOn: false, opens: true, isName: true);
    }

    /**
     * One of them chosen. Where the filters are the page's address, `removeUrl` is the address without it
     */
    public static function choice(string $key, string $icon, string $words, string $value, null|string $removeUrl = null): FilterPill
    {
        return FilterPill::chosen($key, $icon, $words, isName: true, value: $value, removeUrl: $removeUrl);
    }

    /**
     * A chosen country: its flag instead of the icon
     */
    public static function country(string $code, string $name): FilterPill
    {
        return FilterPill::chosen('country', 'country', $name, isName: true, value: $code, flag: $code);
    }

    /**
     * What the filters every list has look like once something is chosen in them
     *
     * @return list<FilterPill>
     */
    public static function states(string $key): array
    {
        return match ($key) {
            'pieces' => [FilterPill::chosen('pieces', 'pieces', 'puzzle_search.chips.pieces', ['%pieces%' => '%filter%'])],
            'brand' => [FilterPill::chosen('brand', 'brand', '%filter%', isName: true)],
            'artist' => [FilterPill::chosen('artist', 'artist', '%filter%', isName: true)],
            'price' => [
                FilterPill::chosen('price', 'price', 'marketplace.filter.price_between', value: 'between'),
                FilterPill::chosen('price', 'price', 'marketplace.filter.price_from', value: 'from'),
                FilterPill::chosen('price', 'price', 'marketplace.filter.price_to', value: 'to'),
            ],
            'difficulty' => array_map(FilterPill::difficulty(...), [...DifficultyTier::cases(), null]),
            default => [],
        };
    }
}
