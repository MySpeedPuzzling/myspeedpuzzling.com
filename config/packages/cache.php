<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return App::config([
    'framework' => [
        'cache' => [
            'default_redis_provider' => '%env(REDIS_CACHE_DSN)%',
            'app' => 'cache.adapter.redis',
            'pools' => [
                // The numbers on a profile link's preview card (GetProfileCardFacts): a day per player, so a card is
                // drawn once a day however many results are added
                'profile_card_numbers_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The site search's folds of the public event and organization texts (SiteSearchFolds): one entry per exact
                // list of texts, a day - folding them on every keystroke cost ~35 µs a text
                'site_search_folds_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Per-request dedup markers for daily activity tracking - one
                // marker per user per day so the terminate subscriber costs one
                // cache read per request instead of a DB write
                'player_activity_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Does an e-mail domain accept mail at all (EmailDomainMailCheck) - a day per domain, so a form
                // never waits on DNS twice for the same domain
                'email_domain_mail_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // What Open Icecat knows about a barcode the catalogue does not (IcecatLookup) - a product 30 days,
                // "not known" 7 days, a failed request never
                'icecat_lookup_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The APNs provider JWT and the FCM access token (ApnsClient, FcmClient): 50 minutes each, shared by
                // every consumer - Apple refuses a provider token renewed more often than every 20 minutes
                'push_provider_token_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // OAuth state + PKCE + rule-4 parked profiles for social login.
                // Server-side instead of the session on purpose: Apple's form_post
                // callback is a cross-site POST that arrives without SameSite=Lax
                // session cookies, and the anonymous start route must stay
                // session-free (#164)
                'social_login_state_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Short-lived single-use codes handed to WJPF at the end of the
                // manual pairing flow. Cache rather than a table: they live ten
                // minutes, self-expire, and the lasting record of who linked when
                // is the wjpf_identity row, not the code.
                // "This browser just signed in with its code" for 60 s, so a
                // duplicate submit of the same code redirects instead of failing
                // (SignInCodeCompletion) - the session it came with is gone
                'sign_in_code_completion_cache' => [
                    'adapters' => ['cache.app'],
                ],
                'wjpf_pairing_code_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Community solve-time distributions behind the guides and the FAQ
                // (SolveTimeDistributionProvider) - one entry per puzzling type,
                // recomputed every 6 hours.
                'solve_time_distribution_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Public hardest / easiest puzzle lists (PuzzleDifficultyRankings):
                // the same for every visitor, cached for an hour. Its own pool so
                // the lists can be flushed on their own
                // (cache:pool:clear difficulty_rankings_cache).
                'difficulty_rankings_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Share of puzzlers holding each achievement tier (AchievementRarityProvider):
                // one aggregate over the badge table, the same for everybody, 15 minutes.
                'achievement_rarity_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // "This week on the ladder" candidates (RatingLadderThisWeek): one ~150 ms statement over the
                // rating snapshots, the same for everybody, 15 minutes like the rating batch
                'rating_ladder_this_week_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Global improvement ratios as they were at the start of a month
                // (PredictionReconstructor) - recomputing one takes a second or two
                // over every repeat solve, and the messenger worker resets the
                // in-memory copy after each message. 7-day TTL.
                'global_improvement_ratio_snapshot_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Marketplace at events: the upcoming events sellers are going to, with
                // their bringing / to-ask counts (GetEventsWithSellersGoing) - the same
                // for every visitor, 10 minutes, keyed by the day.
                'marketplace_events_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Name tag QR codes as SVG (NameTagQrCode), one per participant URL - the same forever, while drawing
                // one costs ~15 ms: a sheet of a few hundred tags would hold a worker for seconds on every view.
                // 90-day TTL.
                'name_tag_qr_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The XP launch switch (XpLaunchReadiness): one shared entry, so every worker and container sees the
                // switch within a request of it being flipped. Clear it after setting xp_settings.launch_ready_at by hand
                'xp_launch_readiness_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The Times boards' rows for a guest (TimesBoardGuestCache): the same for every guest, one minute -
                // the /ladder overview and its lazy tables rebuild every player's best time per statement
                'times_board_guest_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Home feed rows for a guest (HomeFeedGuestCache): the same for every guest, 30 seconds
                'home_feed_guest_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Every entry's best time per Times board (TimesBoardSnapshot): the same for every viewer who hides
                // nobody, ten minutes (newer times and the viewer's own are read live) - the board, its actions ("Show more",
                // the gap row) and the overview's tables share it
                'times_board_snapshot_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // How many spectators each studio holds (StudioSpectators): RealtimeKit's count of the room, kept for a few
                // seconds, plus the places handed out since - one entry per studio
                'online_watch_spectators' => [
                    'adapters' => ['cache.adapter.redis'],
                ],
                // The call's measuring page (CallMeasurementRuns): its one open run and who is there, hours at most
                'call_measurement_cache' => [
                    'adapters' => ['cache.adapter.redis'],
                ],
                // A RealtimeKit call that failed a moment ago (RealtimeKitPause): not asked again for a few seconds
                'live_video_pause' => [
                    'adapters' => ['cache.adapter.redis'],
                ],
                // Insights page parts of one player (InsightsCache): keyed by the batch generation + a fingerprint of the
                // player's results, so a stale entry is never asked for again - disposable (a miss is one recompute),
                // hence the cache Redis, never redis-state. TTL 45 minutes
                'insights_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Every rank of one player on their puzzles for one viewer's pool (GetRanking::allForPlayerCached()):
                // the profile's placing sorts and filter, two minutes, keyed by a fingerprint of the player's own results
                'player_rankings_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The every-brand list of the add/edit-time and puzzle forms (GetManufacturers::allIncludingUnapproved()
                // without parameters): the same for everybody, ~20 ms + hydration on every form build. Keyed by a
                // fingerprint of the brand rows and the secret puzzles, so a new brand shows at once; 1 hour
                'manufacturer_overviews_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The brands' logos by name (GetBrandLogos): for the brand filter of a player's lists, the same for everybody; 1 hour
                'brand_logos_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The puzzle page's related puzzles (GetRelatedPuzzles::forPuzzleCached()): per page which puzzles were
                // chosen, the rows are read fresh. Guests only, mostly crawlers over every puzzle × 6 locales, so 7 days
                // (+ up to 1 day jitter); ~0.4 kB per page, ~20 MB when every page has one
                'related_puzzles_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Amazon SNS signing certificates (SnsMessageVerifier), keyed by their URL
                // In-app store billing: the App Store Server API JWT and Google's OAuth access token, each a few
                // minutes under its expiry (docs/features/mobile-apps/research/H-billing-verification.md §12.4) - a pool,
                // never an instance property (worker mode)
                'store_billing_token_cache' => [
                    'adapters' => ['cache.app'],
                ],
                'sns_certificate_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // Does an event / a round's event have displays (CompetitionDisplaysPresence, competition toolkit D5): asked
                // on every results write, so an event without displays pays no statement for it. Tagged per event, forgotten
                // when its displays change; 5 minutes
                'competition_displays_presence_cache' => [
                    'adapters' => ['cache.app'],
                    'tags' => true,
                ],
                // The guest snapshots of published standings (PublicStandingSnapshots, competition toolkit v2 S1): keyed by the
                // event's generation, which every signalled write replaces - so never stale after a write; 60 s heals the
                // unsignalled ones. Disposable: a miss is one recompute
                'competition_standings_cache' => [
                    'adapters' => ['cache.app'],
                    'default_lifetime' => 60,
                ],
                // Does a published standing count a round / is it published (CompetitionStandingsPresence): asked on every
                // results write, so an event without published standings pays no statement. Tagged per event; 5 minutes
                'competition_standings_presence_cache' => [
                    'adapters' => ['cache.app'],
                    'tags' => true,
                ],
                // The analytics studio's answers (docs/features/competitions-management/analytics-studio.md §2.9, R2, R3):
                // the state 2 s, the analytics and puzzle statistics 10 minutes, an entrant 5 minutes, predictions per player
                // 15 minutes - each keyed by what it depends on (round, stopwatch state, visible puzzles, entrants), so a
                // reveal or a new entrant is a new key. Disposable: a miss is one recompute
                'analytics_studio_cache' => [
                    'adapters' => ['cache.app'],
                    'default_lifetime' => 600,
                ],
                // Which rounds' analytics studios are open (AnalyticsStudioWatch, analytics-studio.md R23): marked by every
                // computed studio state for 180 s, read on every results write - only a watched round publishes the public
                // studio signal. Disposable: a miss = no signal, the studio's poll stays
                'analytics_studio_watch_cache' => [
                    'adapters' => ['cache.app'],
                    'default_lifetime' => 180,
                ],
                // The first screen's community showcase (CommunityShowcase: the cover wall + today in the community, the
                // apps' guest Home): one snapshot for everybody, 10 minutes. Disposable
                'community_showcase_cache' => [
                    'adapters' => ['cache.app'],
                    'default_lifetime' => 600,
                ],
                // "Check your e-mail" of a registration without an account (GuestRegistrationMemo): the name, address and
                // rounds typed, under a random key only that browser's session holds. The person was promised that an
                // unconfirmed request is gone after a day - so never in the session (30 days), and at most 24 hours here.
                // Disposable: a miss is the empty form
                'guest_registration_memo_cache' => [
                    'adapters' => ['cache.app'],
                    'default_lifetime' => 86400,
                ],
                // "Your event is live" (LiveEventShortcuts, docs/features/live-event-shortcut.md): one entry per signed-in
                // player - the events around now they take part in or organise, an empty list for nearly everybody -
                // 3 minutes, forgotten when they join or leave one. Disposable
                'live_event_shortcuts_cache' => [
                    'adapters' => ['cache.app'],
                    'default_lifetime' => 180,
                ],
                // The puzzle database's "popular now" view (PopularPuzzles): the week and month rankings and the strips, three
                // shared entries, fully hydrated, 30 minutes - overwritten every 10 minutes by
                // myspeedpuzzling:refresh-popular-puzzles, the web reads the same pool and keys. Disposable: a miss is one
                // recompute on the request
                'popular_puzzles_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The words puzzles, brands and artists are found by (SearchWords, docs/features/site-search.md "Typing mistakes"):
                // one entry for everybody, a day, built again after the response once it is 15 minutes old. Disposable: a
                // miss is a search without the repair of typing mistakes
                'search_words_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The Community page's person lists (CommunityPeopleLists): Most active and People per scope, the rows of
                // one community stats run, an hour - overwritten by myspeedpuzzling:recalculate-community-stats right after
                // each run, checked against the run on every read. Disposable: a miss is one statement on the request
                'community_people_cache' => [
                    'adapters' => ['cache.app'],
                ],
                // The apps' home-screen widget payload (NativeWidgetCommunity): one snapshot for everybody, 10 minutes -
                // every installed widget asks every 30 minutes, the statements run once per snapshot. Disposable
                'native_widget_cache' => [
                    'adapters' => ['cache.app'],
                    'default_lifetime' => 600,
                ],
            ],
        ],
    ],
]);
