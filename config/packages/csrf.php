<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

// Enable stateless CSRF protection for forms and logins/logouts
return App::config([
    'framework' => [
        'form' => [
            'csrf_protection' => [
                'token_id' => 'submit',
            ],
        ],
        'csrf_protection' => [
            'stateless_token_ids' => [
                'submit',
                'authenticate',
                'logout',
                // Sign-in link request form: rendered on anonymous pages that must stay
                // session-free (#164), so its token id must not fall back to the
                // session-backed manager
                'sign_in_link',
                // The 6-digit code form on the "Check your email" screen - stateless
                // like the request form it follows; the token must not depend on
                // the session that SignInCodePending keeps
                'sign_in_code',
                // Same reason: the "forgot password" form is rendered for anonymous
                // visitors, and a session-backed token would put a cookie on the page
                'request_password_reset',
                // The newsletter signup form sits in the footer of EVERY anonymous
                // page - a session-backed token would kill shared caching site-wide
                'newsletter-subscribe',
                // "Yes, subscribe me" on the page the confirmation e-mail's link opens, always anonymous
                'newsletter-confirm',
                // Unsubscribe landing page is reached from e-mail links, always
                // anonymous
                'newsletter-unsubscribe',
                // E-mail preferences page is reached from e-mail links, always
                // anonymous (token-authenticated)
                'email-preferences',
                // "Delete my account" last-chance page is reached from an e-mail link,
                // possibly anonymous, and must stay session-free (#164)
                'confirm_account_deletion',
                // The "start my free trial" form sits in the layout of every page an eligible
                // player opens (members modal, offer modal) - a session-backed token would
                // start a session on each of them (#164)
                'start_free_trial',
                // The footer's "Turn it on" form for players who switched the newsletter off sits
                // on every page they open - a session-backed token would write the session each time
                'newsletter-turn-on',
                // "Add to / Remove from comparison" sit in the player header and on the pair/team page,
                // pages a player opens all the time - a session-backed token would write the session on each
                'comparison_add',
                'comparison_remove',
                // Undo in the message after a favourite was taken off (UndoRemoveFavoritePlayerController), on the same pages
                'favorite_undo',
                // Marketplace at events (docs/features/marketplace/11-events.md): the picker's Save and the "Bring to
                // event" menu, which sits on every conversation page a seller opens
                'event_offers_picker',
                'sell_swap_bring_to_event',
                // Official results JSON endpoints (OfficialResultsApi): the organiser devices send it as the
                // X-CSRF-Token header, often long after the page was loaded and from a page kept open offline
                'official_results',
                // The round stopwatch's forms (AbstractRoundStopwatchController): its control page and the public
                // projector page stay open for hours on a venue laptop, the Start button on the projector too
                'round_stopwatch',
                // The follow star on the events page (docs/features/events-page/README.md, "Follow"): it sits on a page
                // every player opens, on every row - a session-backed token would write the session on each view
                'event_follow',
                // Selecting several puzzles on a collection page (docs/features/collections/bulk-actions.md): the bar's
                // token is rendered on every collection page a member opens
                'collection_selection',
                // The × hiding a team in the co-puzzler picker (ArchiveCoPuzzlerTeamController): rendered on every
                // add-time form
                'copuzzler_archive',
                // "Connect to my profile" on a personal link of an online competition (CompeteConnectController): the
                // participant page is session-free for everyone, and a phone keeps it open for a whole round
                'compete_connect',
                // "Block" on a line of the lounge's chat (CompeteLoungeBlockController) - the same session-free page
                'compete_lounge_block',
                // "Duplicate" of an event (DuplicateCompetitionController): in every ⋯ menu, on "Manage events" and the
                // edit page
                'competition_duplicate',
                // "Turn into a series" (ConvertCompetitionToSeriesController): in the ⋯ menu of every page of an event
                'competition_convert',
                // Partner finder (docs/features/partner-finder.md): "List me" / "Found my partner" and "I'd like to puzzle
                // with you" sit on every row of a finder page and on the event pages
                'partner_listing',
                'partner_request',
                // "Ask to borrow" (docs/features/wishlist-availability.md): the wishlist's selection bar, the ask sheet, the
                // answer page and the withdraw buttons
                'borrow_request',
                // Sell/swap requests (docs/features/marketplace/12-listing-requests.md): the buyer's selection bar on
                // sell/swap lists and the marketplace, the request sheet, the answer page and the withdraw buttons
                'listing_selection',
                'listing_request',
                // Claiming a spot of an imported event result (docs/features/event-results-import/README.md): "This was my
                // team", "Remove from my profile" and "Not on our team" sit on the puzzle page, round results and result detail
                'event_result_claim',
                // Background photo uploads (PhotoUploadStartController): the add-time form's photos, sent as the
                // X-CSRF-Token header - the form is rendered on every add/edit page and kept open while it is filled in
                'photo_upload',
                // A missed scan's "This one" in the add-time form (LinkSuggestedPuzzleEanController, X-CSRF-Token header):
                // rendered on every add form, sent beside its save
                'scan_suggestion_link',
                // The column chooser of "My data" (docs/features/my-data.md): a small preference form on an owner-only page
                'my_data_columns',
                // Editing one row of "My data" (docs/features/my-data.md "Editing one row"): the row sheets' forms and the
                // cells edited in place (sent as the X-CSRF-Token header) - the table stays open while it is worked on
                'my_data_edit',
                // A competitor's "propose my time" / "Undo" (competition toolkit P1, TimeProposalApi): sent as the X-CSRF-Token
                // header from the competitor page, which stays open for a whole round and resends from its outbox
                'time_proposal',
                // Registering the app's push token (RegisterPushDeviceController, X-CSRF-Token header): the layout of every
                // page a signed-in player opens in the app re-checks the token - a session-backed one would write the session
                'push_device',
                // The token of a lock screen card (RegisterLiveCardTokenController): the same layout, the same reason
                'live_card_token',
                // Photos of the player's own copy (docs/features/collections/home-collection/README.md): the section's forms
                // and attaches on the "Your copy" sheet, which stays open while photos upload
                'copy_photos',
                // A search screen's scanner reports each code it read (RecordScannedBarcodeController,
                // docs/features/barcode-scanner/scan-misses.md): the token is rendered on every page with the header search
                'scanned_barcode',
                // Home's feed (docs/features/home-feed/phase-2-feed.md): the card menus, Customize feed's autosave and the
                // seen beacon - on Home, the page a player opens most
                'home_feed',
                // The Puzzled 2026 public page switch (PuzzledPublicPageSwitchController, docs/features/puzzled-2026.md): on the
                // story's share step, which the apps and the web open without writing a session
                'puzzled_public_page',
                // Reactions on a result and the story share (docs/features/home-feed/phase-3-reactions-share.md): on Home's
                // finish cards and the result detail - also while the feed is off, so not the feed's id
                'result_social',
                // The picture editor (docs/features/result-picture.md): open for as long as somebody plays with a picture
                'result_picture',
                // The month recap (docs/features/month-recap.md): its editor, and the × of its card on Home
                'month_recap',
                // Comments on results (docs/features/home-feed/phase-4-comments.md)
                'result_comments',
                // Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md)
                'puzzle_qa',
                // Hidden results (docs/features/hidden-results.md §6): Show now / Change time / Delete / "not a first try"
                // on the owner's profile, a page the apps keep and refresh
                'hidden_results',
                // Puzzles people bring to an event (docs/features/collections/event-collections.md): adding and removing on
                // the adding page, which stays open while it is searched, and Remove on the list
                'event_collection',
                // The Solo · Pair · Team switch of the puzzle page's estimate card (ChangeEstimateCardTabController): on every
                // puzzle page a member opens - a session-backed token would write the session on each view
                'estimate_card_tab',
                // "Same box" (SameBoxController): a tab of "Suggest changes", open while the box is looked at
                'puzzle_same_box',
                // "Suggest a change" of a box (SuggestBoxChangeController): open while its puzzles are searched and scanned
                'suggest-box-change',
                // Who solves with somebody (StopwatchPeopleWindow): opened from the stopwatch, a page that stays open for hours
                'stopwatch_people',
            ],
        ],
    ],
]);
