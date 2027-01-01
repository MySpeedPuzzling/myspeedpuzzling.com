<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

// Login brute-force protection, consumed inside LoginFormAuthenticator.
// Deliberately NOT the firewall-level `login_throttling` feature, whose listener
// consumes a token on every LoginFailureEvent of the firewall (an expired sign-in
// link or a rejected remember-me cookie included). Chosen while the Auth0
// authenticator failed on every anonymous request, kept after it left
// (2026-09-18): these limiters count password attempts and nothing else.
return App::config([
    'framework' => [
        // The lock of the studio's spectator count (StudioSpectators): on the cache Redis, one key per studio - never
        // LOCK_DSN, which is a Postgres advisory lock per request. Declared here, next to the watch page's limit below;
        // config/packages/lock.php keeps the default lock.
        'lock' => [
            'online_watch' => '%env(REDIS_CACHE_DSN)%',
        ],
        'rate_limiter' => [
            // The join link of an online competition (docs/features/online-competitions/join-link.md §3.4): an
            // unauthenticated form that creates participant rows and mails an address the guest types. Per IP: a
            // household or a club behind one NAT joining several rounds; per event: hundreds of joins in the minutes
            // before a start must pass, a flood must not; per address: the personal link mailed a few times at most.
            'online_join_ip' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '10 minutes',
            ],
            'online_join_event' => [
                'policy' => 'sliding_window',
                'limit' => 1000,
                'interval' => '10 minutes',
            ],
            // The pairing page of a second device (docs/features/online-competitions/venue.md §4): a code of 6 characters
            // out of 887 million, valid 10 minutes and once - per address a few mistyped codes, for the whole site a
            // ceiling far above a hall of 150 pairing at once, far below a guessing run
            'online_pair_ip' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '10 minutes',
            ],
            'online_pair_site' => [
                'policy' => 'sliding_window',
                'limit' => 3000,
                'interval' => '10 minutes',
            ],
            // The code of a shared stopwatch (docs/features/stopwatch.md "Joining"): only codes that open nothing count. Against
            // noise, nobody guesses 128 random bits: a whole club behind one address may scan a code that just ran out
            'stopwatch_join_ip' => [
                'policy' => 'sliding_window',
                'limit' => 300,
                'interval' => '10 minutes',
            ],
            // "Eva wants to puzzle with you" (docs/features/stopwatch.md "The invitation"): every one rings a phone. Per sender two
            // full tables a day; per sender and receiver several puzzles in one evening pass, pestering does not
            'stopwatch_invitations_sender' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '1 day',
            ],
            'stopwatch_invitations_pair' => [
                'policy' => 'sliding_window',
                'limit' => 5,
                'interval' => '1 day',
            ],
            // Keeping a game of puzzle chess (SavePuzzleChessGameController), per player: the phone sends it again until it hears back
            'puzzle_chess_save' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '1 hour',
            ],
            'online_join_email' => [
                'policy' => 'sliding_window',
                'limit' => 5,
                'interval' => '1 hour',
            ],
            // Registering for an event without an account (docs/features/competitions-management/registration.md "Without an
            // account"): e-mails to an address nobody proved - 5 a day over the whole site, so nobody floods a
            // stranger's mailbox. Per IP a club behind one NAT passes, per event the minutes after registration opens do.
            'guest_registration_email' => [
                'policy' => 'sliding_window',
                'limit' => 5,
                'interval' => '24 hours',
            ],
            'guest_registration_ip' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '10 minutes',
            ],
            'guest_registration_event' => [
                'policy' => 'sliding_window',
                'limit' => 600,
                'interval' => '10 minutes',
            ],
            // The online venue's check-in (docs/features/online-competitions/venue.md §3, OnlineVenueAttempts). An address =
            // the client's IP, of IPv6 its /64. Wrong passcodes per address: a guessing run must not pass, a club's typos do.
            'online_venue_wrong' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '10 minutes',
            ],
            // Every other attempt per address: a whole hall behind one connection checks in minutes before the start
            'online_venue_ip' => [
                'policy' => 'sliding_window',
                'limit' => 300,
                'interval' => '10 minutes',
            ],
            // New guest requests for a host's answer per address (CheckInToVenueHandler::request()): a family or a few friends
            // at one connection ask, a script does not fill the hosts' queue - a guest is in at once by the passcode, a QR
            // code or a link, so asking a host is the exception. Beyond it `too_many`; signed-in players are not counted
            'online_venue_requests' => [
                'policy' => 'sliding_window',
                'limit' => 5,
                'interval' => '10 minutes',
            ],
            // Wrong passcodes per venue, from any address: refuses nobody, running out is logged as a warning. A fixed window
            // runs out once; a sliding one hands attempts back one by one, so a long guessing run would warn for each
            'online_venue_venue' => [
                'policy' => 'fixed_window',
                'limit' => 1500,
                'interval' => '10 minutes',
            ],
            // Check-ins that name partners (venue-parts.md §9): each may put somebody of the list into a pair or add new people.
            // Per device (a player's account, the signed number of its cookie); those without either share one per address.
            // What an address may do is for a hall of 150 in teams of four within one window (150 forms, 262 people with the
            // new partners) next to one device that goes on to its own limit (10 forms, 110 people)
            'online_venue_partners' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '10 minutes',
            ],
            'online_venue_partners_unknown' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '10 minutes',
            ],
            'online_venue_partners_ip' => [
                'policy' => 'sliding_window',
                'limit' => 200,
                'interval' => '10 minutes',
            ],
            // Everybody such a form brings in: the person and the new people it made. Used up = the names make nobody new, a
            // host confirms them - no form is refused for it
            'online_venue_partners_people' => [
                'policy' => 'sliding_window',
                'limit' => 400,
                'interval' => '10 minutes',
            ],
            // The private address for solving in advance (venue-parts.md §7): a name a host reads. Per address, as the join link
            'online_advance_ip' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '10 minutes',
            ],
            // Brute force on a single account (keyed email + client IP)
            'login_email_ip' => [
                'policy' => 'sliding_window',
                'limit' => 5,
                'interval' => '1 minute',
            ],
            // Password spraying across many accounts from one IP. Generous limit:
            // competition venues put many players behind one NAT
            'login_ip' => [
                'policy' => 'sliding_window',
                'limit' => 100,
                'interval' => '1 minute',
            ],
            // Slow and spread-out guessing (PasswordGuessGuard): wrong passwords only, per typed address from anywhere and
            // per IP. Used up = the login form asks for the Turnstile check, nobody is locked out. A fixed window runs out
            // once, so it warns once. In the 30 days before 2026-12-22 real people reached 11 an hour and 15 a day per
            // address, 16 a day per IP; the IP's room is for a venue behind one NAT
            'login_wrong_account_hour' => [
                'policy' => 'fixed_window',
                'limit' => 20,
                'interval' => '1 hour',
            ],
            'login_wrong_account_day' => [
                'policy' => 'fixed_window',
                'limit' => 40,
                'interval' => '1 day',
            ],
            'login_wrong_ip_hour' => [
                'policy' => 'fixed_window',
                'limit' => 100,
                'interval' => '1 hour',
            ],
            'login_wrong_ip_day' => [
                'policy' => 'fixed_window',
                'limit' => 300,
                'interval' => '1 day',
            ],
            // The warnings (= Sentry events) about it, for the whole site: a run over made-up addresses must not flood Sentry
            'login_wrong_warning' => [
                'policy' => 'fixed_window',
                'limit' => 5,
                'interval' => '1 hour',
            ],
            // Wrong current passwords on Change password / Change email, per account: whoever sits at a signed-in browser
            // must not guess their way to taking the account over. Only that person is stopped, so it may refuse
            'current_password_wrong' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // New addresses on Change email, per account: each one gets an e-mail, and an account that signs in with
            // Google, Apple… only is asked for no password that would slow it down
            'account_email_change' => [
                'policy' => 'sliding_window',
                'limit' => 5,
                'interval' => '1 hour',
            ],
            // "Email me a sign-in link" is an unauthenticated endpoint that sends mail
            // to an address the caller picks - it must never become a mail cannon.
            // Per address: enough for "it did not arrive, send another", no more.
            'sign_in_link_email' => [
                'policy' => 'sliding_window',
                'limit' => 3,
                'interval' => '15 minutes',
            ],
            'sign_in_link_ip' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '1 hour',
            ],
            // The 6-digit code from the sign-in e-mail (auth UX redesign phase 2). The
            // real cap is per issued code (5 wrong tries, VerifySignInCodeHandler);
            // these stop a guesser from simply asking for fresh codes (per address)
            // or working through many addresses (per IP; generous for venue NATs).
            'sign_in_code_email' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '15 minutes',
            ],
            'sign_in_code_ip' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '15 minutes',
            ],
            // Password reset is the same shape of hazard as the sign-in link: an
            // unauthenticated endpoint that mails an address the caller picks.
            'password_reset_email' => [
                'policy' => 'sliding_window',
                'limit' => 3,
                'interval' => '15 minutes',
            ],
            'password_reset_ip' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '1 hour',
            ],
            // Registration creates rows and sends mail; generous enough for a
            // household or a club behind one NAT, tight enough to be no fun to abuse
            // (D8 - the unique-email form error is only acceptable when the endpoint
            // cannot be enumerated in bulk).
            'registration_ip' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // Codes of the second factor, per account (whoever tries is signed in as them already): 240 guesses
            // a day at most against three valid codes out of a million. A right one gives the tries back
            'two_factor' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // The apps' social sign-in (docs/features/mobile-apps/social-sign-in.md): begin (app WebView) and start
            // (system browser) mint a verifier / an OAuth state each. A sign-in is a tap or two; generous for venue NATs
            'native_auth_ip' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '15 minutes',
            ],
            // ... and complete claims the hand-off (256-bit token + verifier cookie - this only keeps guessers busy)
            'native_auth_complete_ip' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '15 minutes',
            ],
            // One-time browser tickets of the apps (NativeBrowserTicketController), per account - each is a cache entry
            'native_browser_ticket' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '15 minutes',
            ],
            // The apps' visit-error beacon (NativeVisitErrorController): one post per error screen shown
            'native_visit_error_ip' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '15 minutes',
            ],
            // The apps' navigation timing beacon (NativeNavTimingController): a page sends a batch of at most 10 samples
            // when it is hidden or left, or once 10 have gathered - a busy player sends one every minute or two, more is somebody
            // posting by hand (or many phones behind one carrier address: their surplus is lost, nothing else)
            'native_nav_timing_ip' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '15 minutes',
            ],
            // The apps' JavaScript error beacon (NativeJsErrorController): a page sends at most 5, so this is a phone stuck
            // on a broken page or somebody posting by hand
            'native_js_error_ip' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '15 minutes',
            ],
            // ... and what of it becomes a Sentry issue (warning): one report per error (message + file) an hour - the
            // rest is info, counted in Loki ...
            'native_js_error_sentry' => [
                'policy' => 'fixed_window',
                'limit' => 1,
                'interval' => '1 hour',
            ],
            // ... and at most 30 such warnings an hour in all: the Sentry DSN takes 1,000 events an hour for everything
            'native_js_error_sentry_budget' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '1 hour',
            ],
            // Pushes to one player's phones (docs/features/mobile-apps/push-notifications.md): a burst of notifications
            // must not buzz the phone fifty times - the bell keeps everything, the phone gets the first 20 of 10 minutes
            'push_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '10 minutes',
            ],
            // Reactions on results (docs/features/home-feed/phase-3-reactions-share.md "Rate limit"): taps per player
            'result_social_react' => [
                'policy' => 'sliding_window',
                'limit' => 120,
                'interval' => '10 minutes',
            ],
            // The picture editor (docs/features/result-picture.md), per player: a picture handed to the app or a new photo
            // for the result. Its own limit - it never eats into the add form's photo uploads
            'result_picture' => [
                'policy' => 'sliding_window',
                'limit' => 120,
                'interval' => '1 hour',
            ],
            // One reactor bumps (reopens) a result's ResultReactions row at most once a day - on/off/on never keeps
            // re-marking the owner's bell unread (key: reactor + result)
            'reaction_notify_per_reactor' => [
                'policy' => 'fixed_window',
                'limit' => 1,
                'interval' => '24 hours',
            ],
            // Applause: one push per receiver in 3 hours, it tells of all that is unread (D-push-batch)
            'push_reactions_per_player' => [
                'policy' => 'fixed_window',
                'limit' => 1,
                'interval' => '3 hours',
            ],
            // Comments on results (docs/features/home-feed/phase-4-comments.md "Rate limits"): new comments and replies per
            // player - 10 in 10 minutes and 100 a day ...
            'comment_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '10 minutes',
            ],
            'comment_per_player_day' => [
                'policy' => 'sliding_window',
                'limit' => 100,
                'interval' => '24 hours',
            ],
            // ... 20 per result a day (key: player + result) - the result's owners get 60 there, thanking each commenter
            'comment_per_result_player' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '24 hours',
            ],
            'comment_per_result_owner' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '24 hours',
            ],
            // Edits per player
            'comment_edit_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '10 minutes',
            ],
            // Somebody adds several results with the same partner in a row: one push in 10 minutes per receiver and saver, the bell
            // has them all (push-notifications.md "A result added with you")
            'push_added_with_you' => [
                'policy' => 'fixed_window',
                'limit' => 1,
                'interval' => '10 minutes',
            ],
            // A comment push at most every 10 minutes per receiver and result (the bell row carries the rest) ...
            'push_comments_per_result' => [
                'policy' => 'fixed_window',
                'limit' => 1,
                'interval' => '10 minutes',
            ],
            // ... and at most 20 comment pushes per receiver a day
            'push_comments_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '24 hours',
            ],
            // Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md D-limits): questions per player - 3 a day, 10 a week
            'puzzle_question_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 3,
                'interval' => '24 hours',
            ],
            'puzzle_question_per_player_week' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '7 days',
            ],
            // Answers per player - 10 in 10 minutes and 100 a day
            'puzzle_answer_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '10 minutes',
            ],
            'puzzle_answer_per_player_day' => [
                'policy' => 'sliding_window',
                'limit' => 100,
                'interval' => '24 hours',
            ],
            // Tips (written or changed) per player - 10 a day
            'puzzle_tip_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '24 hours',
            ],
            // Helpful toggles per player - 60 in 10 minutes (the asker's mark writes a bell row, once per answer ever)
            'puzzle_qa_helpful' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '10 minutes',
            ],
            // Edits per player
            'puzzle_qa_edit_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '10 minutes',
            ],
            // An "answered" push at most every 10 minutes per question (the bell row carries the rest) ...
            'push_qa_per_question' => [
                'policy' => 'fixed_window',
                'limit' => 1,
                'interval' => '10 minutes',
            ],
            // ... and at most 20 Q&A pushes per receiver a day
            'push_qa_per_player' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '24 hours',
            ],
            // Registering a phone's push token (RegisterPushDeviceController): a page does it once, a token rotation again
            'push_register' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '1 hour',
            ],
            // The token of a lock screen card (RegisterLiveCardTokenController per player, TakeLiveCardTokenController per installation):
            // one per started stopwatch, again when Apple changes it
            'live_card_token' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '1 hour',
            ],
            // "Send me a new code" and correcting an address that bounced - authenticated, so the account is the key
            'email_verification_resend' => [
                'policy' => 'sliding_window',
                'limit' => 3,
                'interval' => '15 minutes',
            ],
            // Codes of the confirmation e-mail, per account and address (CheckEmailConfirmationCode): two valid codes out
            // of a million. A right one gives the tries back; the link in the same e-mail works on
            'email_confirmation_code' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '24 hours',
            ],
            // "E-mail me the account deletion link" - authenticated, so the account is
            // the key. Enough for "it did not arrive, send another", no more.
            'account_deletion_request' => [
                'policy' => 'sliding_window',
                'limit' => 3,
                'interval' => '15 minutes',
            ],
            // The public newsletter signup form mails an address the caller picks
            // (double opt-in confirmation) - same hazard class as the sign-in link.
            // Per address: enough for "it did not arrive, send another", no more - bots typing
            // someone's address in sent them 6 confirmations in 10 hours (2026-10-15), and every
            // one more to a flooded inbox is a soft bounce or a complaint against our sending.
            'newsletter_subscribe_email' => [
                'policy' => 'sliding_window',
                'limit' => 2,
                'interval' => '1 day',
            ],
            'newsletter_subscribe_ip' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '1 hour',
            ],
            // Pictures of an event page's sections (gallery photos, sponsor logos) - stored on the CDN,
            // so a page is no free image hosting. Per player: a big gallery an hour, no more.
            'page_section_image_upload' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '1 hour',
            ],
            // Pictures of an event's displays (competition toolkit D7: logos, sponsor images, backgrounds) - stored on
            // the CDN like the page sections' pictures. Per player.
            'competition_display_image_upload' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '1 hour',
            ],
            // A competitor's "propose my time" (competition toolkit P1, ProposeRoundTimeController): per player and round -
            // one tap, its resends and an undo/propose again or two are far below; a stuck button never floods the judges
            'time_proposal' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '10 minutes',
            ],
            // A competitor's "Change puzzles" of their pending proposal (competition toolkit v2 C2,
            // ChangeTimeProposalPuzzlesController): per player and proposal, its own budget - choosing never eats the taps'
            'time_proposal_puzzles' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '10 minutes',
            ],
            // The feedback form (FeedbackController): every feedback is an e-mail to our inbox, up to 3 screenshots
            // attached (docs/features/feedback-screenshots.md). Per player - far above anybody writing to us, a stop
            // for a script.
            'feedback' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // Claiming a voucher (ClaimVoucherController), per player: a code is worth a permanent discount or free months,
            // so nobody gets to guess them. Far above what a person mistypes
            'voucher_claim' => [
                'policy' => 'sliding_window',
                'limit' => 15,
                'interval' => '1 hour',
            ],
            // In-app store billing (review S3): attach / restore and the Apple intro eligibility, per player - every
            // request is a store API call on our quota. The paywall sends a purchase, a restore and each owned item once
            // per 30 minutes: far below this
            'store_purchase' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '10 minutes',
            ],
            // "I'd like to puzzle with you" in the partner finder (SendPartnerRequestHandler, docs/features/partner-finder.md
            // D6): every request is a notification and an e-mail to somebody else. Per sender, counted in the handler so
            // it holds for every way in - enough to ask everybody worth asking at an event, no inbox cannon.
            'partner_request' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 day',
            ],
            // A claim of a name from an event's participant list (JoinCompetitionController's pick, docs/features/
            // competitions-management/participant-linking.md §10.2): a link or a request to the organiser - per player,
            // enough to correct a wrong pick a few times, no spam of an organiser's queue
            'participant_claim' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '10 minutes',
            ],
            // A personal claim link's page and its buttons (docs/features/competitions-management/participant-linking.md
            // §6.5, ClaimPageLimit): guests per client IP - generous, a venue's shared Wi-Fi at check-in is one address
            // for a whole hall -, signed-in players per player. A guesser of tokens is stopped long before 128 bits
            // mean anything
            'participant_claim_page' => [
                'policy' => 'sliding_window',
                'limit' => 120,
                'interval' => '1 minute',
            ],
            'participant_claim_page_player' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '1 minute',
            ],
            // "This was my team" on an imported event result (ClaimEventResultSlotHandler,
            // docs/features/event-results-import/README.md "Gates"): every claim puts a result on the player's profile and
            // tells its other claimers. Per player, counted in the handler - more teams than anybody puzzled in a day.
            'event_result_claim' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 day',
            ],
            // "Ask to borrow" (AskToBorrowPuzzles, docs/features/wishlist-availability.md): every send is a notification and
            // an e-mail to up to 10 people. Per asker and send, counted in the handler.
            'borrow_request' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // "Could I have these?" (AskForListings, docs/features/marketplace/12-listing-requests.md): every send is a
            // notification and an e-mail to up to 10 sellers. Per buyer and send, counted in the handler.
            'listing_request' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // Background photo uploads straight to object storage (PhotoUploadStartController,
            // docs/features/photo-uploads/README.md): every new place is a photo in our bucket for a day. Only an abuse
            // ceiling, never a real player's: a player adding photos to their old results did ~270 in 2 h (2026-10-19).
            'photo_upload' => [
                'policy' => 'sliding_window',
                'limit' => 2000,
                'interval' => '1 hour',
            ],
            // An event's Photos preview card (EventPhotosCardController, docs/features/galleries.md §5.3), per client IP:
            // a version the server does not keep is drawn on every request, so a script must not make it draw cards
            // all day. Chat apps and crawlers ask once per shared link. No lock, like display_public.
            'event_photos_card' => [
                'policy' => 'sliding_window',
                'limit' => 600,
                'interval' => '1 minute',
                'lock_factory' => null,
            ],
            // Official event photos (AttachEventPhotoController, docs/features/galleries.md §4.3), per player: an organiser
            // uploads a whole event's photos in one go (the cap is 500 an event); photo_upload stays the outer ceiling
            'event_photo_upload_official' => [
                'policy' => 'sliding_window',
                'limit' => 300,
                'interval' => '1 hour',
            ],
            // Community event photos (AttachCommunityEventPhotoController, docs/features/galleries.md §4.3), per player:
            // a player's photos of a day at an event - photo_upload (2000/h) stays the outer ceiling
            'event_photo_upload_community' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '1 hour',
            ],
            // Spreadsheet imports (docs/features/data-import/upload.md): every new upload - direct or with the fallback
            // form - is up to 25 MB in our bucket. 10 an hour per player (the design's number, README "Security and
            // privacy"); signing a still running upload again does not count.
            'data_import_upload' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // Spreadsheet imports by a Google Sheets link (docs/features/data-import/google-sheets.md): every link taken
            // and every "Try again" of a failed fetch is a request of ours to Google and up to 25 MB in our bucket.
            // 10 an hour per player (the design's number, README "Security and privacy").
            'data_import_google' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // "Add" of a spreadsheet import (AddImportRows, docs/features/data-import/adding.md): every accepted one is
            // a batch on the `imports` worker, a notification and an e-mail. Working in portions ("the next 20") is
            // the design, so the limit is generous; what one player can add in a day is bounded by
            // DataImportLimits::MAX_RESULTS_ADDED_PER_DAY, not by this. Per player, counted in the handler.
            'data_import_add' => [
                'policy' => 'sliding_window',
                'limit' => 120,
                'interval' => '1 hour',
            ],
            // "Only a puzzle": puzzles added on their own, private or for everybody. No daily limit on purpose - whoever wants to
            // help the puzzle database may - only a brake against a script. Per player, counted in the controller.
            'only_a_puzzle' => [
                'policy' => 'sliding_window',
                'limit' => 120,
                'interval' => '1 hour',
            ],
            // The analytics studio's heavy JSON (analytics, entrant, predictions - AnalyticsStudioRateLimit,
            // docs/features/competitions-management/analytics-studio.md R6) per client IP: a commentator's tabs stay far
            // below, a scraper walking every round of every event is held to a walk. `state` has none (micro-cached, a
            // venue's screens share one address). 429 with Retry-After
            'analytics_studio_heavy' => [
                'policy' => 'sliding_window',
                'limit' => 600,
                'interval' => '1 minute',
            ],
            // The public display endpoints reached by a display token - the page, its state, its design
            // (CompetitionDisplayRateLimit, D-displays-overlays.md §9.1, competition toolkit G3) - per token AND client IP.
            // A screen fetches its state at most once per 1.5 s while results stream in (the runtime's signal debounce,
            // ~40/min) plus a safety poll a minute; 20 screens of one hall on one link behind one NAT address are then
            // ~820/min at the busiest, and reconnecting all at once adds 3 requests each (page, state, design). 1200 a
            // minute keeps that whole hall far from the limit and stops a loop or a script hammering a link at 20/s.
            // No lock (never LOCK_DSN's Postgres advisory lock per request): a count a few off under a race is fine for
            // a limit this generous. 429 with Retry-After; the display keeps its picture and waits (runtime.js)
            'display_public' => [
                'policy' => 'sliding_window',
                'limit' => 1200,
                'interval' => '1 minute',
                'lock_factory' => null,
            ],
            // A gallery's preview card (docs/features/galleries.md §5.3, GalleryCardController): fetched by chat apps and
            // crawlers for a shared /g/ link, per client address before anything is read - generous, it stops only a loop
            'gallery_card' => [
                'policy' => 'sliding_window',
                'limit' => 600,
                'interval' => '1 minute',
                'lock_factory' => null,
            ],
            // A profile link's preview card (docs/features/profile-link.md, ProfileCardController): like gallery_card
            'profile_card' => [
                'policy' => 'sliding_window',
                'limit' => 600,
                'interval' => '1 minute',
                'lock_factory' => null,
            ],
            // Changes to a player's galleries (docs/features/galleries.md §4.3, GalleryOwnerRequest): add / remove /
            // reorder / cover / visibility / create - per player, generous, it stops only a loop or a script
            'gallery_write' => [
                'policy' => 'sliding_window',
                'limit' => 300,
                'interval' => '1 hour',
                'lock_factory' => null,
            ],
            // The owner arranging an album (docs/features/galleries.md §6.7, ReorderGalleryController): every drag or ← / →
            // tap saves the full order, so arranging a large album is many saves in a few minutes - its own budget, per
            // player, that stops only a loop; the order is idempotent (the last one wins)
            'gallery_reorder' => [
                'policy' => 'sliding_window',
                'limit' => 120,
                'interval' => '1 minute',
                'lock_factory' => null,
            ],
            // Public API catalog search (GET /api/v1/puzzles) - the only unbounded
            // read in V1, so scraping is kept to a walk. Keyed by the token owner
            // (player behind a PAT / auth-code token, client id for client_credentials);
            // rejection is a 429 with Retry-After. Documented on /for-developers and
            // in docs/features/api/README.md - keep the three in sync.
            'api_puzzle_search' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '1 minute',
            ],
            // Sync checks of an API client (POST /api/v1/me/solving-times/lookup, GET …/deleted -
            // docs/features/api/solving-time-sync.md): one budget for both, keyed like the search; a user's "check all"
            // is a handful of requests, a client looping on it is stopped. 429 with Retry-After
            'api_solving_time_sync' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '1 minute',
            ],
            // The participant API of online competitions (`/api/compete/{token}/…`, OnlineParticipantApi) is limited by
            // RedisSlidingWindowLimiterFactory (config/services.php) - one atomic Redis call per request, so the count
            // holds when a phone (or a flood) sends many requests at the same moment; the test environment stands in
            // with framework limiters of the same names (config/packages/test/rate_limiter.php). The watch page's
            // limit counts the same way (online_rate_limiter.online_watch_ip below).
        ],
    ],
    'services' => [
        // The public watch page of a round's studio: its token endpoint (OnlineWatchTokenController) answers anybody, so
        // it is limited per client IP before anything is read - a page asks once when it opens and again after a lost
        // connection, backing off; a household or a mobile network's shared address stays far below, a script does
        // not. Every token also holds a place in the studio for a few seconds (StudioSpectators), so the limit bounds
        // what one address can take there too. One atomic call on the cache Redis like the participant API's limits
        // (RedisSlidingWindowLimiterFactory, its connection online_rate_limiter.redis - config/services.php); the test
        // environment stands in with the framework limiter `online_watch_ip` (config/packages/test/rate_limiter.php).
        // A competitor page's heartbeat (CompetitorHeartbeatController, toolkit reliability T2): per player and round - a page
        // beats every 15 s and on every reconnect/visibility change, a stuck loop or a script is stopped. One atomic call on
        // the cache Redis like the watch page's limit; the test environment stands in with the framework limiter.
        'online_rate_limiter.competitor_heartbeat' => [
            'class' => \SpeedPuzzling\Web\Services\RateLimiting\RedisSlidingWindowLimiterFactory::class,
            'autowire' => true,
            'arguments' => [
                '$redis' => service('online_rate_limiter.redis'),
                '$id' => 'competitor_heartbeat',
                '$limit' => 30,
                '$intervalSeconds' => 60,
                '$keyPrefix' => 'online_rate_limit:',
            ],
        ],
        'online_rate_limiter.online_watch_ip' => [
            'class' => \SpeedPuzzling\Web\Services\RateLimiting\RedisSlidingWindowLimiterFactory::class,
            'autowire' => true,
            'arguments' => [
                '$redis' => service('online_rate_limiter.redis'),
                '$id' => 'online_watch_ip',
                '$limit' => 60,
                '$intervalSeconds' => 60,
                '$keyPrefix' => 'online_rate_limit:',
            ],
        ],
        // Who is on air, for the same page (OnlineWatchPeopleController): every open page reads it once a minute and when a guest
        // comes or goes, so a club watching behind one address needs many more than keys - 200 pages, ten times a minute
        'online_rate_limiter.online_watch_people_ip' => [
            'class' => \SpeedPuzzling\Web\Services\RateLimiting\RedisSlidingWindowLimiterFactory::class,
            'autowire' => true,
            'arguments' => [
                '$redis' => service('online_rate_limiter.redis'),
                '$id' => 'online_watch_people_ip',
                '$limit' => 2_000,
                '$intervalSeconds' => 60,
                '$keyPrefix' => 'online_rate_limit:',
            ],
        ],
        // The round's puzzle, for the same page (OnlineWatchPuzzleController): read at load, on a reveal's push and at its
        // moment - a few reads per page around a reveal; the same room for a club behind one address as the people
        'online_rate_limiter.online_watch_puzzle_ip' => [
            'class' => \SpeedPuzzling\Web\Services\RateLimiting\RedisSlidingWindowLimiterFactory::class,
            'autowire' => true,
            'arguments' => [
                '$redis' => service('online_rate_limiter.redis'),
                '$id' => 'online_watch_puzzle_ip',
                '$limit' => 2_000,
                '$intervalSeconds' => 60,
                '$keyPrefix' => 'online_rate_limit:',
            ],
        ],
        // The Broadcast's program page (OnlineProgram*Controller), per program link (its stored hash, never the link): a page
        // reads its state every 10 s and at a signal (spaced 2 s apart by the page), its names at most every 3 s and a key
        // every few hours - a dozen reads a minute, a few pages (OBS + a check in a browser) far below; a script with a
        // leaked link is not
        'online_rate_limiter.online_program' => [
            'class' => \SpeedPuzzling\Web\Services\RateLimiting\RedisSlidingWindowLimiterFactory::class,
            'autowire' => true,
            'arguments' => [
                '$redis' => service('online_rate_limiter.redis'),
                '$id' => 'online_program',
                '$limit' => 180,
                '$intervalSeconds' => 60,
                '$keyPrefix' => 'online_rate_limit:',
            ],
        ],
    ],
]);
