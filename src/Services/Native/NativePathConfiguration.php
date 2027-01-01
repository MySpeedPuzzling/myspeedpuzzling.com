<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Controller\Native\NativeShortcutController;
use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * The Hotwire Native path configuration the apps load from /native/path-configuration/{ios,android}_v1.json
 * (docs/features/mobile-apps/README.md, phase 1): per-URL behaviour, changed here without a store release - a running
 * app applies a new copy after its background download, tabs excepted.
 *
 * Patterns are regexes the apps match against the path plus query string (iOS by default; Android normalises the URL),
 * so each one is anchored and allows a query. They are built from the router, so a renamed or newly localized path
 * cannot drift away from its rule; the Japanese paths come both as text and percent-encoded. External hosts need no
 * rule: Hotwire Native opens every URL outside the app's domain in an in-app browser on its own.
 */
final readonly class NativePathConfiguration
{
    /**
     * Pages shown as a modal sheet: the sign-in and sign-up funnel (none has a locale in its path).
     */
    public const array MODAL_ROUTES = [
        'login',
        'register',
        'social_register_confirm',
        'social_register_sign_in',
        'sign_in_link_request',
        'sign_in_link_sent',
        'sign_in_code',
        'request_password_reset',
        'password_reset_sent',
        'password_reset',
        'set_password_after_sign_in_link',
    ];

    /**
     * Terms and privacy as pages of their own: a modal too, so from another modal they open on its stack instead of
     * closing it. The iPhone app's sign-up opens them in the page's window instead (_legal_window.html.twig): the
     * modal's screens share one web view, so on the way back the half-filled form was a new, empty one.
     */
    public const array MODAL_READING_ROUTES = [
        'terms_of_service',
        'privacy_policy',
    ];

    /**
     * The top bar's menu (☰, shells advertising `top-bar`): the More page as a sheet - under its own URL, so /more
     * stays a pushed page for older builds.
     */
    public const array MENU_SHEET_ROUTES = [
        'native_menu',
    ];

    /**
     * The Community page's scope sheet (docs/features/home-feed/phase-1-community.md): World, your country, every country
     * - a sheet like the menu's (iOS half height with a grabber, dragged to full; Android a modal, Back closes it). A tap
     * is a default-context visit: the sheet closes and the scope opens on the screen below.
     */
    public const array SCOPE_SHEET_ROUTES = [
        'players_scope',
    ];

    /**
     * Customize feed of Home's feed (docs/features/home-feed/phase-2-feed.md): a modal at the default (large) detent - a
     * long form with a list, not a short task (HIG); every switch saves on change, so the shell's ✕ or a drag down loses
     * nothing. Done answers /refresh_historical_location: the sheet closes and Home reloads under it.
     */
    public const array FEED_SETTINGS_ROUTES = [
        'hub_feed_settings',
    ];

    /**
     * Asking a question about a puzzle, leaving a tip and editing either (docs/features/home-feed/phase-5-puzzle-qa.md
     * D-app-forms): creating an item is a modal task (HIG, Material 3) - a full-height modal at the default detent, never
     * refreshed by a pull (the draft would go); success answers /refresh_historical_location, the modal closes and the
     * page below refreshes in place. Fallback if a device walk finds trouble: drop a route here and it is a pushed page.
     */
    public const array QA_FORM_ROUTES = [
        'puzzle_qa_ask',
        'puzzle_qa_tip',
        'puzzle_qa_edit',
    ];

    /**
     * "Who applauded" from a feed card (docs/features/home-feed/phase-3-reactions-share.md): a short, dismissible list -
     * iOS a sheet at the medium detent with a grabber, dragged to large; Android the modal bottom sheet, Back closes it
     * first. A tap on a name is a default-context visit (the sheet closes, the profile opens).
     */
    public const array REACTIONS_SHEET_ROUTES = [
        'result_social_reactions',
    ];

    /**
     * The recap prediction card's "Why?" (docs/features/insights/README.md §3 "Prediction windows"): three facts and a
     * link - iOS a sheet at the medium detent with a grabber, Android the modal bottom sheet, Back closes it first. The
     * web shows the same facts in place on the recap.
     */
    public const array PREDICTION_SHEET_ROUTES = [
        'added_time_recap_prediction',
        // Pair/team estimates (docs/features/pair-team-predictions/README.md): the puzzle card's line-up chooser and a
        // list's "Estimates for" - iOS medium detent with a checkmark list, Android modal bottom sheet with radios
        'puzzle_line_up_chooser',
        'estimates_for',
    ];

    /**
     * A result's share sheet (every Share entry of an owner opens it, phase-3-reactions-share.md "The share sheet"): a
     * modal at the large detent (the card's preview needs the height), never refreshed by a pull
     */
    public const array SHARE_SHEET_ROUTES = [
        'result_social_share',
    ];

    /**
     * The apps' native search screen (docs/features/site-search.md, bridge component `search`): the shell's own screen -
     * a native search field and scan button above this page - presented full screen. Its own URL, linked only for
     * shells advertising `search`, so older builds never meet it.
     */
    public const array SEARCH_SCREEN_ROUTES = [
        'native_search',
    ];

    /**
     * Full-screen stories (Puzzled 2026, docs/features/puzzled-2026.md): a full-screen modal over the
     * tab - tapping and swiping belong to the story, so no swipe-down dismiss and no pull-to-refresh; the shell's own
     * close (iOS) and system Back (Android) end it. The owner's opt-in public page is the same story (read-only), so
     * it opens the same way. Matched by the whole path, so the card images and the colour picture under the same
     * prefix are no modal. Android: the plain web fragment in the modal context (full screen), not the bottom sheet;
     * `modal_style` and `modal_dismiss_gesture_enabled` are iOS properties.
     *
     * The picture editor (docs/features/result-picture.md) opens the same way: a creative task over the whole screen where
     * a finger moves the label and the photo - a sheet's drag down would close it in the middle of that.
     */
    public const array FULL_SCREEN_STORY_ROUTES = [
        'puzzled_story',
        'puzzled_public',
        'result_picture',
        // The month recap's editor: pages are swiped and dragged (docs/features/month-recap.md)
        'month_recap',
    ];

    /**
     * Android only, otherwise the same: puzzle chess (docs/features/puzzle-chess.md "The apps' whole screen"). Back stops its
     * clocks before it leaves. The iPhone's ✕ on a page over the whole screen does not ask the page (ModalClose.swift), so
     * there it stays an ordinary page until an app is out whose ✕ does.
     */
    public const array ANDROID_FULL_SCREEN_ROUTES = [
        'puzzle_chess',
    ];

    /**
     * Pages with a layout of their own that keeps its one look: the year's story, paper and the organisers' guide. No
     * dark sheet there and nothing told to the shell - the address says it (property `look`).
     */
    public const array LIGHT_LAYOUT_ROUTES = [
        'puzzled_story',
        'puzzled_public',
        'collection_labels',
        'league_puzzle_plan_print',
        'organizer_guide',
    ];

    /**
     * iOS: the custom view controller of the search screen (SceneController → SearchScreen)
     */
    public const string IOS_SEARCH_VIEW_CONTROLLER = 'search';

    /**
     * Android: the search screen's fragment (MspSearchFragment); a shell without it falls back to the plain web
     * fragment (`fallback_uri`)
     */
    public const string ANDROID_SEARCH_URI = 'hotwire://fragment/search';

    /**
     * Every page both apps show as a modal (base.html.twig renders them without the web header in the apps). Whether a page is one
     * in the app that asks says isModal().
     */
    public const array ALL_MODAL_ROUTES = [...self::MODAL_ROUTES, ...self::MODAL_READING_ROUTES, ...self::MENU_SHEET_ROUTES, ...self::SCOPE_SHEET_ROUTES, ...self::FEED_SETTINGS_ROUTES, ...self::QA_FORM_ROUTES, ...self::REACTIONS_SHEET_ROUTES, ...self::PREDICTION_SHEET_ROUTES, ...self::SHARE_SHEET_ROUTES, ...self::SEARCH_SCREEN_ROUTES, ...self::FULL_SCREEN_STORY_ROUTES];

    /**
     * Pages where pulling down would throw away what the player is typing or timing.
     */
    public const array NO_PULL_TO_REFRESH_ROUTES = [
        'puzzle_add',
        'stopwatch',
    ];

    /**
     * More pages where a pull would lose work (night 2026-12-04, docs/features/mobile-apps/polish.md) - matched by the
     * route's whole path (`exactPatternsFor`): a static prefix like `/en/puzzle` or `/{_locale}` would switch the
     * refresh off on every page under it. Only pages the apps visit: a form that only answers into `modal-frame` (a
     * Bootstrap modal over the page) is never a visit, and POST-only routes are never one either. iOS (Hotwire 1.3.1)
     * knows only this list; Android also skips the pull for any touch inside `[data-native-prevent-pull-to-refresh]`,
     * which `native_feel_controller.js` puts on the page once a form on it is touched.
     */
    public const array NO_PULL_TO_REFRESH_EXACT_ROUTES = [
        // The two-factor code. Not a sheet like the sign-in pages: when the 30 days end every open tab asks for it, and
        // Android kept the other tabs' sheets after the code was given; a tab's page starts over with the sign-in
        'two_factor_challenge',
        // The code of the confirmation e-mail and the address to correct: a page of the tab for the same reason
        'confirm_email',
        'correct_email_address',
        // A running clock, a live entry, the camera
        'round_stopwatch',
        'manage_round_stopwatch',
        'compete_page',
        // A solve recorded in advance: the same clock and camera (venue-parts.md §7)
        'compete_advance',
        'competitor_page',
        'live_results',
        'live_results_shell',
        'online_studio',
        // The Studio's Stage tab: on air, a camera and a slide deck (venue-parts.md §3)
        'online_stage',
        // The Broadcast's director page: on air, the program's preview (venue-parts.md §3 "As built: B")
        'online_broadcast',
        'multiscan',
        'finish_stopwatch',
        // A chat and a draft message
        'conversation_detail',
        'start_conversation',
        'start_marketplace_conversation',
        // Typed forms: the player's own data
        'edit_time',
        'edit_profile',
        'settings_developers',
        'finish_profile',
        'change_account_email',
        'change_account_password',
        'account_set_password',
        'private_profile_viewers',
        'my_data',
        'my_data_puzzle_row',
        'my_data_result_row',
        'my_fields',
        'my_fields_edit',
        'data_import_new',
        'feedback',
        'report_content',
        // The online event's join link form (docs/features/online-competitions/join-link.md §3.4)
        'online_join_page',
        // The online venue's check-in form (docs/features/online-competitions/venue.md §3)
        'online_venue_page',
        // "Send your time" on the venue (venue-parts.md §5)
        'online_venue_send_time',
        // A solve in advance (venue-parts.md §7): the typed name, the host's check with a reason
        'online_advance_ask',
        'online_advance_run',
        'request_api_access',
        'claim_voucher',
        // Library, lists and the marketplace
        // Puzzles people bring to an event: the search of the adding page, the organiser's settings
        'event_collection_add',
        // Adding to a collection somebody shared
        'shared_collection_add',
        // An organization's collection: attach it, hand it over, detach it (organization-collections.md)
        'organization_collection',
        'manage_event_collection',
        'manage_series_collection',
        'create_collection',
        'edit_collection',
        'edit_system_collection',
        'edit_collection_item_comment',
        'collection_add',
        'collection_move',
        'collection_item_arrived',
        // Settings and short forms people fill in slowly: who sees a collection, a league's rules, a rating of a
        // transaction, a hidden result
        'collection_sharing',
        'league_settings',
        'rate_transaction',
        'hidden_result_edit',
        'hidden_result_change_time',
        'edit_solved_puzzles',
        'edit_unsolved_puzzles',
        'edit_wish_list',
        'edit_lend_borrow_list_settings',
        'edit_sell_swap_list_settings',
        'edit_sell_swap_list_item',
        'sellswap_add',
        'sell_swap_mark_reserved',
        'sellswap_mark_sold',
        'lend_puzzle',
        'borrow_puzzle',
        'pass_puzzle',
        // The catalogue and the community
        'puzzle_suggest_change',
        'puzzle_same_box',
        'same_puzzle_window',
        'puzzle_box_suggest_change',
        'unlisted_puzzle_add_to_catalogue',
        'unlisted_puzzle_add_solve',
        'unlisted_puzzle_edit_solve',
        // "Only a puzzle", a new one: typed, with a photo
        'only_a_puzzle_new',
        'artist_claim',
        'artist_page_request',
        'edit_artist_page',
        'feature_request_create',
        'feature_request_edit',
        'partner_listing_form',
        // An event's Photos page (docs/features/galleries.md §6.7): a pull during an upload (E2) would throw its queue away
        'event_photos',
        'edition_photos',
        // Galleries (docs/features/galleries.md §6.7): arranging an album, the bulk picker
        'my_gallery',
        'gallery_pick',
        'photos_select',
        // Galleries G3: the people an album is shared with (a typed-form page: the player picker)
        'gallery_sharing',
        // Events: the wizard, the organisers' editors and the drag editors
        'event_wizard_basics',
        'event_wizard_basics_edit',
        'event_wizard_extras',
        'event_wizard_link_results',
        'event_wizard_past',
        'event_wizard_past_puzzles',
        'event_wizard_puzzle',
        'event_wizard_puzzles',
        'event_wizard_structure',
        'event_wizard_series_basics',
        'event_wizard_series_basics_edit',
        'event_wizard_series_dates',
        'event_wizard_series_next_dates',
        'event_wizard_series_link_results',
        'edit_competition',
        'edit_competition_series',
        'duplicate_competition',
        'add_competition_round',
        'edit_competition_round',
        'add_puzzle_to_round',
        'move_competition_round',
        'move_edition',
        'add_events_to_series',
        'series_online_timing',
        'create_organization_from_series',
        'add_organization',
        'edit_organization',
        'manage_competition_registration',
        'add_registration_question',
        'edit_registration_question',
        'choose_registration_rounds',
        'my_registration',
        'guest_registration',
        'guest_registration_link',
        'participants_sheet',
        'competition_referees',
        'generate_table_layout',
        'round_seating',
        'edit_competition_display',
        'competition_display_settings',
        'add_competition_standing',
        'edit_competition_standing',
        'add_competition_advancement_step',
        'edit_competition_advancement_step',
        'online_round_settings',
        'add_page_section',
        'edit_page_section',
    ];

    /**
     * Pages that start their tab over (`replace_root`): where signing out lands.
     */
    public const array REPLACE_ROOT_ROUTES = [
        'native_signed_out',
    ];

    /**
     * Android only (`replace_root`): where the e-mailed sign-in link lands in the Android app - the Me tab's start under
     * its own name (NativeTabController::SIGNED_IN, LoginLinkSuccessHandler). Not on iOS: its shell takes any
     * `replace_root` but a tab's start URL for the sign-out landing and moves it to Home.
     */
    public const array ANDROID_REPLACE_ROOT_ROUTES = [
        'native_signed_in',
    ];

    /**
     * The tap on "Puzzlers I follow" (NativeWidgetOpenController, only with `show=following`): Home starts over on its
     * Following chip. Pushed, it was a second Home over the tab's own, with a Back button. Both shells route it in the
     * Home tab, so iOS's rule above (a `replace_root` elsewhere goes to Home) has nothing to move.
     */
    public const string FOLLOWING_WIDGET_TAP_PATTERN = '^/native/widget/open\\?show=following(?:&.*)?$';

    /**
     * Pages with their own layout and no Turbo (venue screens, embeds, print sheets, the analytics studio, the asset
     * recovery page): a WebView visit would hang into the error screen, and a WebView cannot print - the shells open
     * them in the system browser (`open_externally`, docs/features/mobile-apps/native-chrome.md WP13).
     */
    public const array EXTERNAL_ROUTES = [
        'competition_display',
        'standing_embed',
        'league_embed',
        'event_analytics_studio',
        'edition_analytics_studio',
        'asset_recovery',
        'print_round_tables',
        'round_seating_print',
        'competition_name_tags',
        'online_links_qr_sheet',
        // The Broadcast's program page for OBS: standalone, no Turbo - an OBS browser source opens it, never the apps
        'online_program',
        // A commentator seat's page (B3): standalone, no Turbo - a browser with a camera and a microphone, never the apps
        'online_broadcast_seat',
        'online_broadcast_host_seat',
    ];

    /**
     * Files (CSV exports, images): a WebView has nothing to show for them - the system browser downloads them. A
     * signed-in one gets there with a one-time ticket (NativeBrowserTicketController).
     *
     * A route listed here or in EXTERNAL_ROUTES is answered to the ticket's player in a sub-request, which skips
     * `access_control`: it must protect itself (#[IsGranted], a voter or an own-player check), must not stream its body
     * (the player's token is gone by then) and runs with a fully authenticated token even after a remember-me sign-in.
     */
    public const array DOWNLOAD_ROUTES = [
        'export_puzzler_data_download',
        'export_puzzle_library_download',
        'export_competition_participants',
        'download_competition_participant_template',
        'results_desk_export',
        'online_links_csv',
        'participants_claim_links_csv',
        'result_image',
        'xp_share_card',
        // QR codes to save or print (night 2026-12-04, R2-8): a WebView answers a `download` link with a visit
        'puzzle_qr_code_image',
        'ravensburger_puzzle_month_qr_code_image',
        'competition_referees_qr_code',
        'online_venue_qr',
        // A shared gallery's preview card (docs/features/galleries.md §5.3): only chat apps fetch it, never linked in a page
        'gallery_card',
        // A profile link's preview card (docs/features/profile-link.md): only chat apps fetch it; its QR code is a picture
        // in the modal, saved by a long press
        'profile_card',
        'profile_qr_code_image',
        // A Puzzled 2026 share image (docs/features/puzzled-2026.md): the apps hand it to the `share` bridge, never visit it
        'puzzled_card',
        'puzzled_community_card',
        // A result's story card (docs/features/home-feed/phase-3-reactions-share.md): handed to the `share` bridge or saved
        'result_social_story_card',
        // The picture editor's temporary address (docs/features/result-picture.md): the same, and the editor's own pictures
        'shared_picture',
        'result_picture_source',
        // "Add to my calendar" (docs/features/event-calendar.md): a WebView shows such a file as text, the phone's browser hands it to
        // the calendar
        'own_event_calendar',
    ];

    /**
     * Pages that answer a file only for one query parameter: route => the parameter (`name=value`).
     */
    public const array DOWNLOAD_QUERIES = [
        'online_accuracy' => 'format=csv',
    ];

    /**
     * The apps' own system-browser hand-off (NativeBrowserTicketController): always outside the app.
     */
    public const array BROWSER_HANDOFF_ROUTES = [
        'native_browser_ticket_open',
        'native_browser_open',
    ];

    private const string ANY_QUERY = '(?:\\?.*)?$';

    /**
     * Where saving a time lands (`form_result`) and the add form itself (`add_form`): the shells that know these
     * properties (AddFlow.swift / AddFlow.kt) replace a pushed form by its result, keep the Add tab's root a form and
     * never stack form → result → form there (Jan 2026-12-02). Shells without them push as before - the presentation
     * of these pages does not change for the installed 1.0.0 build.
     *
     * iOS gets `add_form` for the blank form only (blankPatternsFor): for a form opened for one puzzle the shell reset
     * the Add tab and pushed the form in the same moment, the two loads collided and that puzzle stayed the tab's first
     * screen - no Back, and a tap on Add only scrolled (2026-12-16, native-chrome.md "The add flow"). Without the property
     * the form is pushed like any page, and a tab already stuck on one starts over when Add is tapped.
     *
     * Android's shell waits for the emptied tab, so a form for one puzzle keeps it there. But it puts only that one back on
     * top: a form opened for something its query names (`?competition=…`, `?box_with=…`) came out blank in the Add tab.
     * Those go without it on both, pushed like any page (2027-01-01).
     */
    public const array FORM_RESULT_ROUTES = [
        'added_time_recap',
        'added_tracking_recap',
    ];

    /**
     * The mark on the address of an ordinary page that a form of the apps has just led to ("Don't show this result yet" ->
     * the profile, "Puzzle to collection" -> the collection). The page itself cannot be a `form_result`: opening a
     * collection from the library would replace the library. Nothing on the server reads the mark.
     */
    public const array AFTER_FORM = ['added' => '1'];

    /**
     * Where those forms lead. The shells compare the address with the mark by its path only, so a form opened from the very
     * page still goes back to it. The plain address is compared the same way: a form on the marked page that leads to the
     * plain one stays there and does not lay the page over itself.
     */
    public const array FORM_LEADS_TO_ROUTES = [
        'player_profile',
        'collection_detail',
        'system_collection_detail',
    ];

    public const array ADD_FORM_ROUTES = [
        'puzzle_add',
    ];

    /**
     * Every page that renders the add-result form as the page (_solving_time_form.html.twig): the apps' native-feel
     * helpers (native_feel_controller.js - haptics, the pull-to-refresh attribute) are never rendered there - the add
     * form must never break. The edit-time form also opens as a modal over other pages (edit-time_modal.html.twig in
     * `#modal-frame`); there the controller ignores every event from inside `#modal-frame` and the time form itself.
     */
    public const array TIME_FORM_ROUTES = [
        'puzzle_add',
        'finish_stopwatch',
        'edit_time',
    ];

    /**
     * The long-press link menu (Open / Share / Copy link, bridge component `link-menu`, docs/features/mobile-apps/
     * native-chrome.md "Link menu") is not offered for a link to these URLs - property `link_menu: false`, read by the
     * shells for links to the app's own site. The sign-in funnel (MODAL_ROUTES), the system-browser pages,
     * downloads and the app-only `/native/` pages: signing out and the e-mailed sign-in link's check, any GET page whose
     * path carries a secret (`LINK_MENU_SECRET_VARIABLE` - claim links, competitor pages, password reset, e-mail
     * preferences...) and any URL with a secret in its query (`LINK_MENU_SECRET_QUERY`, signed unsubscribe links among
     * them). Whether a link is a navigation at all (not a button, a form action or a modal) the page decides with CSS
     * (`_native-app.scss`): only the server's own rules, no new binary, decide either.
     */
    public const array LINK_MENU_OFF_ROUTES = [
        'logout',
        'sign_in_link_check',
    ];

    /** A path variable carrying a secret: its route's links get no menu */
    public const string LINK_MENU_SECRET_VARIABLE = '/token|ticket|secret|signature|hash/i';

    /** A query parameter carrying a secret (UriSigner's `_hash` / `_expiration` too) - not anchored: anywhere in the query */
    public const string LINK_MENU_SECRET_QUERY = '[?&](?:token|ticket|signature|code|_hash|_expiration)=';

    private const string ANDROID_DEFAULT_URI = 'hotwire://fragment/web';

    private const string ANDROID_MODAL_URI = 'hotwire://fragment/web/modal/sheet';

    /**
     * Android: the menu as a navigation drawer - a side sheet from the start edge (MspWebSideSheetFragment, Jan
     * 2026-12-11, docs/features/mobile-apps/native-chrome.md "Navigation drawer"); a build without it falls back to the
     * bottom sheet (`fallback_uri`)
     */
    public const string ANDROID_DRAWER_URI = 'hotwire://fragment/web/modal/drawer';

    public function __construct(
        private RouterInterface $router,
        private NativeAppLinks $appLinks,
        private OnlineEventPages $onlineEventPages,
    ) {
    }

    public static function isModal(string $route, Platform $platform): bool
    {
        return in_array($route, self::ALL_MODAL_ROUTES, true)
            || ($platform === Platform::Android && in_array($route, self::ANDROID_FULL_SCREEN_ROUTES, true));
    }

    /**
     * @return array{settings: object, rules: list<array{patterns: list<string>, properties: array<string, bool|string>}>}
     */
    public function for(Platform $platform): array
    {
        $android = $platform === Platform::Android;

        $default = ['context' => 'default', 'pull_to_refresh_enabled' => true];
        $modal = ['context' => 'modal', 'pull_to_refresh_enabled' => false];

        if ($android) {
            $default['uri'] = self::ANDROID_DEFAULT_URI;
            $modal['uri'] = self::ANDROID_MODAL_URI;
        }

        return [
            'settings' => (object) [],
            'rules' => [
                ['patterns' => ['.*'], 'properties' => $default],
                ['patterns' => $this->patternsFor(self::NO_PULL_TO_REFRESH_ROUTES), 'properties' => ['pull_to_refresh_enabled' => false]],
                ['patterns' => $this->exactPatternsFor(self::NO_PULL_TO_REFRESH_EXACT_ROUTES), 'properties' => ['pull_to_refresh_enabled' => false]],
                ['patterns' => $this->patternsFor([...self::MODAL_ROUTES, ...self::MODAL_READING_ROUTES]), 'properties' => $modal],
                // The menu sheet's and the Community scope sheet's whole paths only - their static prefix is /native,
                // every app page. iOS opens them at half height, dragged up to full (Hotwire's `modal_style: medium` =
                // detents medium + large, applied when the sheet is presented); Android's bottom sheet has no such property
                ['patterns' => $this->exactPatternsFor([...self::MENU_SHEET_ROUTES, ...self::SCOPE_SHEET_ROUTES, ...self::REACTIONS_SHEET_ROUTES, ...self::PREDICTION_SHEET_ROUTES]), 'properties' => $android ? $modal : [...$modal, 'modal_style' => 'medium']],
                // Android: the menu opens as the navigation drawer from the start edge; older builds keep the sheet
                ...($android ? [['patterns' => $this->exactPatternsFor(self::MENU_SHEET_ROUTES), 'properties' => ['uri' => self::ANDROID_DRAWER_URI, 'fallback_uri' => self::ANDROID_MODAL_URI]]] : []),
                // The story card's share page: a modal at the default (large) detent, no pull-to-refresh
                ['patterns' => $this->exactPatternsFor(self::SHARE_SHEET_ROUTES), 'properties' => [...$modal, 'pull_to_refresh_enabled' => false]],
                // Customize feed: a modal at the default detent, never refreshed by a pull (a switch could be mid-save)
                ['patterns' => $this->exactPatternsFor(self::FEED_SETTINGS_ROUTES), 'properties' => [...$modal, 'pull_to_refresh_enabled' => false]],
                // Puzzle Q&A forms: the same - a modal at the default detent, never refreshed by a pull (the typed text)
                ['patterns' => $this->exactPatternsFor(self::QA_FORM_ROUTES), 'properties' => [...$modal, 'pull_to_refresh_enabled' => false]],
                // The native search screen: full screen over the tab (no backdrop, no sheet), a tapped result is a
                // default-context visit - Hotwire closes the screen and pushes the page on the tab it was opened from
                [
                    'patterns' => $this->exactPatternsFor(self::SEARCH_SCREEN_ROUTES),
                    'properties' => $android
                        ? ['context' => 'modal', 'pull_to_refresh_enabled' => false, 'uri' => self::ANDROID_SEARCH_URI, 'fallback_uri' => self::ANDROID_DEFAULT_URI]
                        : ['context' => 'modal', 'pull_to_refresh_enabled' => false, 'modal_style' => 'full', 'view_controller' => self::IOS_SEARCH_VIEW_CONTROLLER],
                ],
                [
                    'patterns' => $this->exactPatternsFor(self::FULL_SCREEN_STORY_ROUTES),
                    'properties' => $android
                        ? ['context' => 'modal', 'pull_to_refresh_enabled' => false, 'uri' => self::ANDROID_DEFAULT_URI]
                        : ['context' => 'modal', 'pull_to_refresh_enabled' => false, 'modal_style' => 'full', 'modal_dismiss_gesture_enabled' => false],
                ],
                ...($android ? [['patterns' => $this->exactPatternsFor(self::ANDROID_FULL_SCREEN_ROUTES), 'properties' => ['context' => 'modal', 'pull_to_refresh_enabled' => false, 'uri' => self::ANDROID_DEFAULT_URI]]] : []),
                // iOS swaps the root without an animation (`animated: false`): a sign-out from the menu sheet on another
                // tab lands at Home right after the auth-state restart already replaced Home's root, and the landing can
                // be routed twice - animated root replacements overlapping on Home's navigation controller left its
                // last page without a view, a blank Home until the next tab switch (QA 2026-12-04, native-chrome.md
                // "Signing out from the menu sheet"). Android's shell has no such property
                ['patterns' => $this->patternsFor(self::REPLACE_ROOT_ROUTES), 'properties' => $android ? ['presentation' => 'replace_root'] : ['presentation' => 'replace_root', 'animated' => false]],
                ['patterns' => [self::FOLLOWING_WIDGET_TAP_PATTERN], 'properties' => $android ? ['presentation' => 'replace_root'] : ['presentation' => 'replace_root', 'animated' => false]],
                ...($android ? [['patterns' => $this->exactPatternsFor(self::ANDROID_REPLACE_ROOT_ROUTES), 'properties' => ['presentation' => 'replace_root']]] : []),
                ['patterns' => $this->exactPatternsFor(self::FORM_RESULT_ROUTES), 'properties' => ['form_result' => true]],
                ['patterns' => $this->exactPatternsFor(self::FORM_LEADS_TO_ROUTES, array_fill_keys(self::FORM_LEADS_TO_ROUTES, http_build_query(self::AFTER_FORM))), 'properties' => ['form_result' => true, 'query_string_presentation' => 'replace']],
                ['patterns' => $this->plainPatternsFor(self::FORM_LEADS_TO_ROUTES), 'properties' => ['query_string_presentation' => 'replace']],
                ['patterns' => $this->blankPatternsFor(self::ADD_FORM_ROUTES, orForOne: $android), 'properties' => ['add_form' => true]],
                [
                    'patterns' => [
                        ...$this->exactPatternsFor([...self::EXTERNAL_ROUTES, ...self::DOWNLOAD_ROUTES, ...self::BROWSER_HANDOFF_ROUTES]),
                        ...$this->exactPatternsFor(array_keys(self::DOWNLOAD_QUERIES), self::DOWNLOAD_QUERIES),
                    ],
                    'properties' => ['open_externally' => true],
                ],
                ['patterns' => $this->linkMenuOffPatterns(), 'properties' => ['link_menu' => false]],
                // The whole address, never patternsFor(): `/en/collection/{id}/labels` would keep every collection light
                ['patterns' => $this->exactPatternsFor($this->lightRoutes()), 'properties' => ['look' => 'light']],
                ...$this->tabRules(),
            ],
        ];
    }

    /**
     * Property `link_menu: false` (LINK_MENU_OFF_ROUTES): the URLs of the app's own site whose links get no long-press
     * menu.
     *
     * @return list<string>
     */
    private function linkMenuOffPatterns(): array
    {
        return array_values(array_unique([
            '^/native(?:[/?].*)?$',
            ...$this->patternsFor([...self::MODAL_ROUTES, ...self::LINK_MENU_OFF_ROUTES]),
            ...$this->exactPatternsFor([...self::EXTERNAL_ROUTES, ...self::DOWNLOAD_ROUTES, ...self::BROWSER_HANDOFF_ROUTES, ...$this->routesWithSecretInPath()]),
            ...$this->exactPatternsFor(array_keys(self::DOWNLOAD_QUERIES), self::DOWNLOAD_QUERIES),
            self::LINK_MENU_SECRET_QUERY,
        ]));
    }

    /**
     * Property `look: light` (docs/features/dark-mode.md): the addresses that never turn dark, so a shell paints its bars
     * light before the page has loaded. Only pages: a form's own address or what a script reads is never opened.
     *
     * @return list<string> canonical names
     */
    private function lightRoutes(): array
    {
        $routes = [...self::LIGHT_LAYOUT_ROUTES, ...$this->onlineEventPages->routesStayingLight()];
        $pages = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $route->getDefault('_canonical_route');
            $canonicalName = is_string($canonicalName) ? $canonicalName : $name;

            $isPage = ($route->getMethods() === [] || in_array('GET', $route->getMethods(), true)) && !str_starts_with($route->getPath(), '/api/');

            if ($isPage && in_array($canonicalName, $routes, true)) {
                $pages[] = $canonicalName;
            }
        }

        return array_values(array_unique($pages));
    }

    /**
     * Canonical names of the GET routes with a path variable carrying a secret (LINK_MENU_SECRET_VARIABLE) - from the
     * router, so a new claim or confirmation link is covered without a list to forget. The framework's own `_*` routes
     * (the dev profiler) are skipped.
     *
     * @return list<string>
     */
    public function routesWithSecretInPath(): array
    {
        $names = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $methods = $route->getMethods();

            if (str_starts_with($name, '_') || ($methods !== [] && !in_array('GET', $methods, true))) {
                continue;
            }

            foreach ($route->compile()->getPathVariables() as $variable) {
                if (is_string($variable) && preg_match(self::LINK_MENU_SECRET_VARIABLE, $variable) === 1) {
                    $canonicalName = $route->getDefault('_canonical_route');
                    $names[] = is_string($canonicalName) ? $canonicalName : $name;

                    break;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Property `tab`: which tab the shell opens an incoming link or a quick action in
     * (docs/features/mobile-apps/links-and-quick-actions.md). Read only by the shells' link routing - a visit inside a
     * tab ignores it. A URL without it opens in the tab in front.
     *
     * @return list<array{patterns: list<string>, properties: array<string, string>}>
     */
    private function tabRules(): array
    {
        $patternsByTab = [];

        foreach (NativeShortcutController::TABS as $shortcut => $tab) {
            $patternsByTab[$tab][] = '^/native/shortcut/' . $shortcut . '(?:\\?.*)?$';
        }

        foreach (array_unique(NativeAppLinks::ROUTES) as $tab) {
            $patternsByTab[$tab] = [...($patternsByTab[$tab] ?? []), ...$this->appLinks->patternsForTab($tab)];
        }

        $rules = [];

        foreach ($patternsByTab as $tab => $patterns) {
            $rules[] = ['patterns' => $patterns, 'properties' => ['tab' => $tab]];
        }

        return $rules;
    }

    /**
     * @param list<string> $routeNames canonical names - every locale of a localized route is included
     * @return list<string>
     */
    private function patternsFor(array $routeNames): array
    {
        $patterns = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $route->getDefault('_canonical_route');

            if (!in_array(is_string($canonicalName) ? $canonicalName : $name, $routeNames, true)) {
                continue;
            }

            foreach ($this->pathVariants($route) as $path) {
                $patterns[] = $path;
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * Patterns of each route's path without its optional variables and without a query: the blank page only, not the one
     * opened for something (`/en/puzzle-add`, never `/en/puzzle-add/{puzzleId}` or `/en/puzzle-add?competition=…`).
     *
     * @param list<string> $routeNames canonical names - every locale of a localized route is included
     * @param bool $orForOne also `/en/puzzle-add/{puzzleId}`, whatever its query
     * @return list<string>
     */
    private function blankPatternsFor(array $routeNames, bool $orForOne = false): array
    {
        $patterns = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $route->getDefault('_canonical_route');

            if (!in_array(is_string($canonicalName) ? $canonicalName : $name, $routeNames, true)) {
                continue;
            }

            $path = rtrim($route->compile()->getStaticPrefix(), '/');

            foreach ([$path, implode('/', array_map(rawurlencode(...), explode('/', $path)))] as $variant) {
                $patterns[] = '^' . self::escape($variant) . ($orForOne ? '(?:/?|/[^/?]+(?:\?.*)?)$' : '/?$');
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * Patterns of the whole path of each route - its variables as one path segment each - for rules that must not
     * catch other pages under the same prefix (`/en/series/{slug}/…/analytics-studio` is not every series page).
     *
     * @param list<string> $routeNames canonical names - every locale of a localized route is included
     * @param array<string, string> $requiredQueries canonical name => a query parameter (`name=value`) the URL must carry
     * @return list<string>
     */
    private function exactPatternsFor(array $routeNames, array $requiredQueries = []): array
    {
        $patterns = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $route->getDefault('_canonical_route');
            $canonicalName = is_string($canonicalName) ? $canonicalName : $name;

            if (!in_array($canonicalName, $routeNames, true)) {
                continue;
            }

            $query = isset($requiredQueries[$canonicalName])
                ? '\\?(?:.*&)?' . self::escape($requiredQueries[$canonicalName]) . '(?:&.*)?$'
                : self::ANY_QUERY;

            foreach ([false, true] as $encoded) {
                $patterns[] = '^' . $this->exactPath($route, $encoded) . $query;
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * The same, but only without a query
     *
     * @param list<string> $routeNames canonical names
     * @return list<string>
     */
    private function plainPatternsFor(array $routeNames): array
    {
        return array_map(static fn (string $pattern): string => substr($pattern, 0, -strlen(self::ANY_QUERY)) . '$', $this->exactPatternsFor($routeNames));
    }

    private function exactPath(Route $route, bool $encoded): string
    {
        $pattern = '';

        foreach (explode('/', ltrim($route->getPath(), '/')) as $segment) {
            if (preg_match('/^\{!?(\w+)[^}]*\}$/', $segment, $variable) === 1 && $route->hasDefault($variable[1])) {
                $pattern .= '(?:/[^/?]+)?';

                continue;
            }

            $pattern .= '/';

            foreach (preg_split('/(\{[^}]+\})/', $segment, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $pattern .= match (true) {
                    // Only our languages: `/native/{_locale}/search` must not catch `/native/shortcut/search`
                    $part === '{_locale}' && $route->hasRequirement('_locale') => '(?:' . $route->getRequirement('_locale') . ')',
                    str_starts_with($part, '{') => '[^/?]+',
                    default => self::escape($encoded ? rawurlencode($part) : $part),
                };
            }
        }

        return $pattern;
    }

    /**
     * @return list<string>
     */
    private function pathVariants(Route $route): array
    {
        $compiled = $route->compile();
        $hasVariables = $compiled->getPathVariables() !== [];
        $prefix = rtrim($hasVariables ? $compiled->getStaticPrefix() : $route->getPath(), '/');

        if ($prefix === '') {
            $prefix = '/';
        }

        $variants = [$prefix];
        $encoded = implode('/', array_map(rawurlencode(...), explode('/', $prefix)));

        if ($encoded !== $prefix) {
            $variants[] = $encoded;
        }

        $tail = $hasVariables ? '(?:/[^?]*)?' : '/?';

        return array_map(
            static fn (string $path): string => '^' . self::escape($path) . $tail . '(?:\?.*)?$',
            $variants,
        );
    }

    private static function escape(string $path): string
    {
        return (string) preg_replace('/[.\\\\+*?\[\]^$(){}|]/', '\\\\$0', $path);
    }
}
