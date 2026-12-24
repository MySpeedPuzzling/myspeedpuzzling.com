<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One filter in the row above a list (templates/filters/_bar.html.twig, docs/design-system/filters.md). A yes/no filter:
 * a tap switches it, its key goes to the component's action.
 */
readonly final class FilterPill
{
    /**
     * @param string $icon of our own set (docs/design-system/icons.md)
     * @param string $label a translation key
     */
    public function __construct(
        public string $key,
        public string $icon,
        public string $label,
        public bool $isOn,
    ) {
    }
}
