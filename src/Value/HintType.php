<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum HintType: string
{
    case MarketplaceDisclaimer = 'marketplace_disclaimer';
    case MarketplaceSettingsChecklist = 'marketplace_settings_checklist';
    case FeatureRequestsIntro = 'feature_requests_intro';
    case GettingStartedChecklist = 'getting_started_checklist';
    // "Add your country" on the Players page and the player's own profile (docs/features/players-page/README.md)
    case PlayersCountryNudge = 'players_country_nudge';
    case MarketplaceAtEvents = 'marketplace_at_events';
    // "How achievements work" on top of the achievements reference - collapses to one line, can be opened again
    case AchievementsExplainer = 'achievements_explainer';
    // "Complete your profile" on the player's own profile - missing details with links to their fields (docs/features/player-timezone.md)
    case ProfileCompletion = 'profile_completion';
    // The partner finder card on an event page (docs/features/partner-finder.md D8) - dismissed once for good, the
    // "Find a partner" button stays
    case PartnerFinderCard = 'partner_finder_card';
    // "Always verify" with the common traps on the merge and change-request reviews (docs/features/puzzle-approvals.md
    // "Verify before you merge") - collapses to its red summary line once the reviewer clicked "Got it"
    case ModerationVerifyTraps = 'moderation_verify_traps';
    // "N puzzles in your collection have no barcode yet" on the player's own library and collections
    // (docs/features/puzzles-needing-improvement.md "Scan the barcodes of your puzzles") - dismissed once for good
    case CollectionBarcodes = 'collection_barcodes';
    // The Puzzled 2026 entry card on the Hub and the player's own profile (docs/features/puzzled-2026.md "Entry points")
    // - × hides it for good on both; the story stays in the account menu
    case Puzzled2026Entry = 'puzzled_2026_entry';
    // "Get your MSP Rating" (the qualification bars) on the MSP Rating page - folds to one line and stays folded
    // (docs/features/leaderboards.md "MSP Rating")
    case MspRatingQualification = 'msp_rating_qualification';
    // Retired 2026-12-10: the gift voucher strip on the membership page and the lava-lamp gift promo card (Home, own
    // profile, membership page) gave way to a one-time announcement modal (AnnouncementModal::GiftVoucher). Nothing
    // shows them any more; the cases stay because dismissed_hint rows of both exist and the column maps to this enum.
    case GiftVoucherStrip = 'gift_voucher_strip';
    case GiftVoucherPromo = 'gift_voucher_promo';

    // Not banners: "the player opened this from the Getting started guide", stored the same
    // way so the guide can tick steps that leave no other trace (docs/features/getting-started-guide.md)
    case GuideStatisticsSeen = 'guide_statistics_seen';
    case GuideLeaderboardSeen = 'guide_leaderboard_seen';
}
