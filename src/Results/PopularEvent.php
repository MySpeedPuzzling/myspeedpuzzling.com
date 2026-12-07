<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PopularEventKind;

/**
 * A public event or series named by the popular view - re-checked against the public visibility rules on every read
 * (PopularPuzzleVisibility::visibleEvents()). Link: Series -> `competition_series_detail` {slug}, Competition ->
 * `event_detail` {slug}; no slug = no link.
 */
readonly final class PopularEvent
{
    public function __construct(
        public PopularEventKind $kind,
        public string $id,
        public string $name,
        public null|string $shortcut,
        public null|string $slug,
    ) {
    }

    public function key(): string
    {
        return $this->kind->value . ':' . $this->id;
    }
}
