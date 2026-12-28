<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One line of a group in the menus of the site's own pages (SiteMenuGroup)
 */
final readonly class SiteMenuLine
{
    public function __construct(
        public string $route,
        /** For own_icon(), or a glyph `bi-…` (_icon_named.html.twig) */
        public string $icon,
        /** A translation key */
        public string $label,
        /** Null: in every menu */
        public null|SiteMenuPlace $only = null,
    ) {
    }

    public function isIn(SiteMenuPlace $place): bool
    {
        return $this->only === null || $this->only === $place;
    }
}
