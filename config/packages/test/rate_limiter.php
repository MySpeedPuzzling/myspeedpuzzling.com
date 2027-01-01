<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

// The limiter cache is not rolled back between tests or runs (DAMA only wraps
// the database), so the shared per-IP budget would trip on rapid successive
// local runs - every BrowserKit request comes from the same client IP. The
// per-email limiter keeps production limits; tests use randomized emails.
return App::config([
    'framework' => [
        // CI's tests run no Redis: the studio's spectator count locks in the process (the kernel of one request)
        'lock' => [
            'online_watch' => 'in-memory',
        ],
        'rate_limiter' => [
            // Per IP and per event, outliving the test like login_ip: the join link's limits are tested with their own
            // factory (OnlineJoinControllerTest)
            'online_join_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'online_pair_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // JoinStopwatchControllerTest has a factory of its own
            'stopwatch_join_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // StopwatchInvitationTest has factories of its own
            'stopwatch_invitations_sender' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 day',
            ],
            'stopwatch_invitations_pair' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 day',
            ],
            // SavePuzzleChessGameControllerTest has a factory of its own
            'puzzle_chess_save' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'online_pair_site' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'online_join_event' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // The online venue's limits: out of the way of the tests - OnlineVenueAttemptsTest has its own factories
            'online_venue_wrong' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'online_venue_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // Tested with its own addresses (OnlineVenueDoorTest::testOneAddressDoesNotFillTheGuestsQueue)
            'online_venue_requests' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'online_advance_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'online_venue_venue' => [
                'policy' => 'fixed_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'login_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
            ],
            // Per IP like login_ip; the per-account ones keep production's limits
            'login_wrong_ip_hour' => [
                'policy' => 'fixed_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'login_wrong_ip_day' => [
                'policy' => 'fixed_window',
                'limit' => 100000,
                'interval' => '1 day',
            ],
            // Per player, and the limiter cache outlives the test (and the run): the limit is tested with its own factory
            'push_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // Per player, outliving the test like push_per_player: the reaction limits are tested with their own factories
            'result_social_react' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'push_reactions_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '24 hours',
            ],
            // Comments (phase-4-comments.md): per player / result, and the fixture players are the same in every run - so
            // out of reach here; the limits are tested with their own factories (ResultCommentRateLimitsTest,
            // CommentPushLimitsTest)
            'comment_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'comment_per_player_day' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '24 hours',
            ],
            'comment_per_result_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '24 hours',
            ],
            'comment_per_result_owner' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '24 hours',
            ],
            'comment_edit_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'push_added_with_you' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'push_comments_per_result' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'push_comments_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '24 hours',
            ],
            // The picture editor's uploads, per player: out of reach however often the tests run within an hour
            'result_picture' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // Puzzle Q&A: out of reach for the fixture players (PuzzleQaLimitsTest swaps in in-memory limiters of production's shape)
            'puzzle_question_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '24 hours',
            ],
            'puzzle_question_per_player_week' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '7 days',
            ],
            // Answers per player - 10 in 10 minutes and 100 a day
            'puzzle_answer_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'puzzle_answer_per_player_day' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '24 hours',
            ],
            // Tips (written or changed) per player - 10 a day
            'puzzle_tip_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '24 hours',
            ],
            // Helpful toggles per player - 60 in 10 minutes (the asker's mark writes a bell row, once per answer ever)
            'puzzle_qa_helpful' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // Edits per player
            'puzzle_qa_edit_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // An "answered" push at most every 10 minutes per question (the bell row carries the rest) ...
            'push_qa_per_question' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // ... and at most 20 Q&A pushes per receiver a day
            'push_qa_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '24 hours',
            ],
            'push_register' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'live_card_token' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // Per client IP, and every test request comes from the same one - a test of the limit sends its own address
            'native_auth_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '15 minutes',
            ],
            // Per account, and the fixture players sign in again in every test and every run
            'native_browser_ticket' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '15 minutes',
            ],
            'native_visit_error_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '15 minutes',
            ],
            'native_js_error_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '15 minutes',
            ],
            // Per client IP, and every test request comes from the same one - a test of the limit sends its own address
            'native_nav_timing_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '15 minutes',
            ],
            // Per error (message + file) the production limit stays: each test reports an error of its own
            'native_js_error_sentry_budget' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'native_auth_complete_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '15 minutes',
            ],
            // Per player, and the test players are the same in every run - a test of the limit uses it up and resets it
            'voucher_claim' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // Per player, and the test players are the same in every run
            'store_purchase' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            'feedback' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // Per sender, and the test players are the same in every run - a test of the limit uses it up and resets it
            'partner_request' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 day',
            ],
            // Per player, and the test players are the same in every run - a test of the limit uses it up and resets it
            'participant_claim' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // Outliving the test like login_ip; GuestRegistrationControllerTest looks at the address's limit with its own
            // address each time
            'guest_registration_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // Per client IP, and every test request comes from the same one - a test of the limit sends its own address
            'participant_claim_page' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
            ],
            // Per player, and the test players are the same in every run - a test of the limit uses it up and resets it
            'participant_claim_page_player' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
            ],
            'event_result_claim' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 day',
            ],
            'borrow_request' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'listing_request' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'newsletter_subscribe_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'sign_in_link_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // Fixture players upload in many tests and runs - the budget would trip within an hour of local runs
            'page_section_image_upload' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // Per player and round, and the fixture rounds are the same in every run - the test of the limit sets its own
            'time_proposal' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '10 minutes',
            ],
            // Per player and proposal - the proposal ids are new in every run, the budget is the production one
            'time_proposal_puzzles' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '10 minutes',
            ],
            'competition_display_image_upload' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // Fixture players start imports in many tests and runs - the test of the limit uses the budget up itself
            'data_import_upload' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'data_import_google' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'data_import_add' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            'only_a_puzzle' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // Every test comes from one IP - a test of the 429 uses a key of its own
            'analytics_studio_heavy' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
            ],
            // The displays' public endpoints: every test comes from one IP with the fixtures' links - a test of the 429
            // uses up a key of its own
            'display_public' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
            ],
            // Fixture organisers attach event photos in many tests and runs - a test of the 429 uses up a key of its own
            'event_photo_upload_official' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // Fixture players start photo uploads in many tests and runs
            'photo_upload' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 hour',
            ],
            // The online competitions' participant API: production counts with RedisSlidingWindowLimiterFactory
            // (config/services.php - atomic on the cache Redis, RedisSlidingWindowLimiterTest); these framework
            // limiters stand in without Redis (config/services_test.php points the API at them). Every test comes from
            // one IP and uses the fixture's links - the limits would trip within a minute of local runs. Tests of a 429
            // read the limit and use up a key of their own.
            'online_participant_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_participant_rate_limits',
            ],
            'online_heartbeat' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_participant_rate_limits',
            ],
            'online_participant' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_participant_rate_limits',
            ],
            'online_participant_events' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_participant_rate_limits',
            ],
            'online_participant_media' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_participant_rate_limits',
            ],
            'online_people_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_participant_rate_limits',
            ],
            'online_people' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_participant_rate_limits',
            ],
            // The watch page's token endpoint: the same - production counts with RedisSlidingWindowLimiterFactory
            // (config/packages/rate_limiter.php), this one stands in (the alias below); a test of the 429 uses up a key
            // of its own
            // The competitor heartbeat (toolkit reliability T2): the same; a test of the 429 uses up a key of its own
            'competitor_heartbeat' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_participant_rate_limits',
            ],
            'online_watch_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_watch_rate_limits',
            ],
            'online_watch_people_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_watch_rate_limits',
            ],
            'online_watch_puzzle_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_watch_rate_limits',
            ],
            // The Broadcast's program page (per link): the same - a test of the 429 uses up a link of its own
            'online_program' => [
                'policy' => 'sliding_window',
                'limit' => 100000,
                'interval' => '1 minute',
                'lock_factory' => null,
                'cache_pool' => 'online_watch_rate_limits',
            ],
        ],
    ],
    'services' => [
        'online_rate_limiter.online_watch_ip' => [
            'alias' => 'limiter.online_watch_ip',
        ],
        'online_rate_limiter.online_watch_people_ip' => [
            'alias' => 'limiter.online_watch_people_ip',
        ],
        'online_rate_limiter.online_watch_puzzle_ip' => [
            'alias' => 'limiter.online_watch_puzzle_ip',
        ],
        'online_rate_limiter.competitor_heartbeat' => [
            'alias' => 'limiter.competitor_heartbeat',
        ],
        'online_rate_limiter.online_program' => [
            'alias' => 'limiter.online_program',
        ],
    ],
]);
