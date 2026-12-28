<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One filter in the row above a list (templates/filters/_bar.html.twig, docs/design-system/filters.md):
 *
 * - `new FilterPill(...)`: yes or no, a tap switches it
 * - `FilterPill::link(...)`: the same where the filters are the page's address
 * - `FilterPill::opens(...)`: opens its part of the sheet, nothing chosen yet
 * - `FilterPill::round(...)`: yes or no for one round of an event, with the dot of its colour instead of an icon
 * - `FilterPill::chosen(...)`: what is chosen there, with its own × - one pill per value where several can be chosen
 */
readonly final class FilterPill
{
    /**
     * @param string $key goes to the component's action as `filter` and names the filter's part of the sheet
     * @param string $icon of our own set (docs/design-system/icons.md), or the logo of a service in Bootstrap Icons (`bi-instagram`)
     * @param string $label a translation key, or a name as it is stored (`isName`)
     * @param null|string $value which one of several values the × takes away
     * @param array<string, string> $parameters of the translation
     * @param null|string $level the difficulty level's own picture instead of the icon
     * @param null|string $flag a chosen country's code: its flag instead of the icon
     * @param null|string $removeUrl where the filters are the page's address: the address without this choice, its × is a link
     * @param null|string $toggleUrl there a yes/no pill is a link too: the address with it switched
     * @param null|string $named the filter's name (a translation key) in front of a choice that says nothing by itself:
     *                           "Difficulty: Unknown"
     * @param null|string $dot the colour of a small dot instead of the icon: a round's own
     * @param null|int $count how many there are of it, small behind the words while it is off
     */
    public function __construct(
        public string $key,
        public string $icon,
        public string $label,
        public bool $isOn,
        public bool $opens = false,
        public null|string $value = null,
        public array $parameters = [],
        public bool $isName = false,
        public null|string $level = null,
        public null|string $flag = null,
        public null|string $removeUrl = null,
        public null|string $toggleUrl = null,
        public null|string $named = null,
        public null|string $dot = null,
        public null|int $count = null,
    ) {
    }

    public static function link(string $key, string $icon, string $label, bool $isOn, string $toggleUrl): self
    {
        return new self($key, $icon, $label, $isOn, toggleUrl: $toggleUrl);
    }

    public static function round(string $roundId, string $name, string $color, bool $isOn): self
    {
        return new self($roundId, '', $name, $isOn, isName: true, dot: $color);
    }

    public static function opens(string $key, string $icon, string $label): self
    {
        return new self($key, $icon, $label, isOn: false, opens: true);
    }

    /**
     * @param array<string, string> $parameters
     */
    public static function chosen(
        string $key,
        string $icon,
        string $label,
        array $parameters = [],
        bool $isName = false,
        null|string $value = null,
        null|string $level = null,
        null|string $flag = null,
        null|string $removeUrl = null,
        null|string $named = null,
    ): self {
        return new self($key, $icon, $label, true, true, $value, $parameters, $isName, $level, $flag, $removeUrl, named: $named);
    }

    /**
     * A chosen difficulty level, null = the puzzles without one
     */
    public static function difficulty(null|DifficultyTier $tier): self
    {
        return new self(
            'difficulty',
            'difficulty',
            $tier?->translationKey() ?? 'puzzle_intelligence.difficulty.tiers.unknown',
            isOn: true,
            opens: true,
            value: (string) ($tier->value ?? 0),
            level: $tier?->icon() ?? 'diff-unknown',
            named: $tier === null ? 'puzzle_intelligence.difficulty.filter_label' : null,
        );
    }
}
