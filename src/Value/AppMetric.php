<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What app_metric_day counts (docs/features/activity-analytics.md "Daily counts"): only things no other table holds.
 */
enum AppMetric: string
{
    // The guest Home of the apps was opened (NativeWelcomeController)
    case GuestOpen = 'guest_open';
    // Players who opened the membership page that day, each once per device kind; segment = `member` / `not_member`
    case MembershipPage = 'membership_page';
    // A /get-app link was followed to a store or our app page; segment = AppLinkSource
    case GetAppClick = 'get_app_click';
}
