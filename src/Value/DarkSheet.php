<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which sheet makes a page dark (Services\PageAppearance decides, docs/design-system/dark.md "Two dark sheets"). The value is
 * its Encore entry; a page links one of them, never both.
 */
enum DarkSheet: string
{
    case Purple = 'dark';

    /** As the dark look was before: for an app whose bars are compiled in coral */
    case Coral = 'dark-coral';
}
