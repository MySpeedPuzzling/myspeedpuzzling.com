<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PopularChipKind;

/**
 * The one "why" chip of a popular row: `event` is set for PopularChipKind::Event only (its name is the chip's text,
 * linked to its page).
 */
readonly final class PopularPuzzleChip
{
    public function __construct(
        public PopularChipKind $kind,
        public null|PopularEvent $event = null,
    ) {
    }
}
