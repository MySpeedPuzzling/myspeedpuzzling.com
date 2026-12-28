<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The colours of a chart that are others in the dark look. The value is the name of a CSS variable
 * (assets/styles/_chart-colours.scss): assets/chart_colours.js puts the colour in before Chart.js sees it. Only that script reads
 * the names: a legend in the page takes its colour from a class. A colour that is the same in both looks stays a plain one in the chart's own class.
 */
enum ChartColour: string
{
    case Ink = 'var(--chart-ink)';
    case InkSoft = 'var(--chart-ink-soft)';
    case InkSoftCompare = 'var(--chart-ink-soft-compare)';
    case Grid = 'var(--chart-grid)';
    case GridCompare = 'var(--chart-grid-compare)';
    case Zero = 'var(--chart-zero)';
    case Surface = 'var(--chart-surface)';
    case You = 'var(--chart-you)';
    case YouSoft = 'var(--chart-you-soft)';
    case Other = 'var(--chart-other)';
    case OtherArea = 'var(--chart-other-area)';
    case Rest = 'var(--chart-rest)';
    case Tie = 'var(--chart-tie)';
    case Fastest = 'var(--chart-fastest)';
    case Hint = 'var(--chart-hint)';
}
