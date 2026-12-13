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

    // The stores' own numbers (ImportStoreStatistics), device = the app; a few days late, replaced by each import.
    // People who installed the app for the first time (Apple: first-time downloads, Google: new user installs)
    case StoreInstalls = 'store_installs';
    // Apple only: downloaded again by somebody who had it before
    case StoreRedownloads = 'store_redownloads';
    // Apple: only of people who share analytics with developers
    case StoreUninstalls = 'store_uninstalls';
    // People who looked at the store page
    case StorePageViews = 'store_page_views';
    // Installs that came from a tagged link; segment = its campaign (AppLinkSource). Small numbers are withheld
    case StoreCampaignInstalls = 'store_campaign_installs';
    // Google only: the average rating so far x 100 (a day's value, never summed)
    case StoreRating = 'store_rating';
}
