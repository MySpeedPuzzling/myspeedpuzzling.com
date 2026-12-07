<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a popular puzzle's event chip (or an "At events this week" card) names: a series - every edition and series pick
 * of it together (`COALESCE(c.series_id, pst.competition_series_id)`), linked to competition_series_detail - or a
 * standalone event, linked to event_detail.
 */
enum PopularEventKind: string
{
    case Competition = 'competition';
    case Series = 'series';
}
