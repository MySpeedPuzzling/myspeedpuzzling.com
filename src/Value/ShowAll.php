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
}
