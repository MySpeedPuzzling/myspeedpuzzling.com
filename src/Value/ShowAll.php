<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Show all" under a list that goes on (templates/_show_more.html.twig): offered only up to this many rows - more at once
 * is a page nobody can use and a heavy answer. Longer lists grow step by step.
 */
final class ShowAll
{
    public const int UP_TO = 500;

    /**
     * A list whose rows are all in the page shows so many at first (templates/_rows_in_steps.html.twig; the same number stands
     * in assets/rows_in_steps.js and _show-more.scss). Nothing is loaded, so "Show all" has no limit there
     */
    public const int ROWS_IN_THE_PAGE = 50;
}
