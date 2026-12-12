<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The NDJSON exports of `GET /internal-api/ai/exports/{name}` for the myspeedpuzzling/ai repository
 * (docs/features/internal-api.md "AI exports") - the value is the path segment. Rows come from GetAiExportRows.
 */
enum AiExport: string
{
    case Solves = 'solves';
    case Shelf = 'shelf';
    case Wishes = 'wishes';
    case Lends = 'lends';
    /** What people typed into the site and puzzle search (docs/features/search-query-log.md) - no player behind it */
    case Searches = 'searches';
    case Market = 'market';
    case Catalogue = 'catalogue';
    case Decisions = 'decisions';
    case Notifications = 'notifications';
    /** Pushes sent to the apps and whether they were opened (docs/features/mobile-apps/push-notifications.md "Opens") */
    case Pushes = 'pushes';
    /** Every stored prediction of a time (solving_time_prediction) next to its outcome - the prediction model's residual lab */
    case Predictions = 'predictions';
}
