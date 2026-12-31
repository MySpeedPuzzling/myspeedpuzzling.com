<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The apps' page cache (Turbo's snapshot cache) per route - docs/features/mobile-apps/native-chrome.md "Page cache".
 * Every page says through its `turbo-cache-control` meta (base.html.twig) whether a WebView may keep a copy of it:
 *
 * - class A (`INSTANT_ROUTES`): Back shows the copy the player left, at once and without a request (`no-preview`: used
 *   by restore visits only - Back, Hotwire's "previous page", iOS's hand-off from the ☰ sheet - never as the preview of
 *   a forward visit, which would blink on iOS; a visit that already carries a response never meets a copy, Hotwire
 *   iOS #276). Only pages whose content changes rarely, where minutes old is fine: no counter,
 *   badge or list that moves with other players' activity, no live part, no form whose state matters, nothing that
 *   marks something read. `assets/native_page_cache.js` keeps the copies honest (10-minute age cap, every WebView's
 *   copies dropped on any form, Live Component action, redirect or change of account, nothing restored with a modal,
 *   the search or a busy component open);
 * - class B (`REFRESH_ROUTES`, stage B): the same `no-preview` copy for Back, and the page carries
 *   `<meta name="msp-page-cache" content="refresh">`: once the copy is shown, `assets/native_page_refresh.js` fetches the
 *   page and morphs the fresh `<main>` into it in place (scroll, open sections, typed text and Live Components kept;
 *   each Live Component re-renders itself). Pages whose content moves with other players' activity, but where the copy
 *   being wrong for one round trip is fine: no clock, no form whose state matters, nothing that marks something read;
 * - class C, everything else: `no-cache`, fetched fresh as before. Forgetting a page here makes it fresh, never stale.
 *   The C pages of `REVISIT_ROUTES` carry REFRESH_META all the same: never kept for Back, but refreshed in place when
 *   shown again (a tab switch, the app back in front - native-chrome.md "Fresh when shown again"); every other page
 *   then gets only its account notices.
 *
 * The web always sends `no-cache` (its Back fetches the page fresh and scrolls to the old place), and so does any shell that does not
 * advertise both `top-bar` and `nav-badges`: those builds draw unread counts from the page itself (the slim web header,
 * unread icons in `button`), which a restored copy would show stale. NativeSnapshotPolicyTest keeps the C lists out of A
 * and B.
 */
final readonly class NativeSnapshotPolicy
{
    public const string FRESH = 'no-cache';

    /** Turbo uses the copy for a restore visit only, never as a preview of a forward visit */
    public const string BACK_ONLY = 'no-preview';

    /**
     * The shells that take their unread counts from `button`'s numbers - the badge rule needs them. The top bar draws
     * the count badges only for a shell advertising both (native/_nav_buttons.html.twig)
     */
    public const array SHELL_COMPONENTS = ['top-bar', 'nav-badges'];

    /**
     * Class A: route => why minutes old is fine here.
     */
    public const array INSTANT_ROUTES = [
        'faq' => 'questions and answers; the times quoted come from the solve-time distribution cached for 6 hours',
        'guides' => 'the list of the English guides',
        'guide_what_is_speed_puzzling' => 'an article; its numbers come from the solve-time distribution cached for 6 hours',
        'guide_speed_puzzling_tips' => 'an article; its numbers come from the solve-time distribution cached for 6 hours',
        'guide_average_puzzle_time' => 'an article with a table of the solve-time distribution, cached for 6 hours',
        'guide_puzzle_time_by_pieces' => 'an article with a table of the solve-time distribution, cached for 6 hours',
        'guide_puzzle_time_for_pieces' => 'an article with a table of the solve-time distribution, cached for 6 hours',
        'guide_puzzle_time_pairs_and_teams' => 'an article with tables of the solve-time distribution, cached for 6 hours',
        'data_deletion' => 'how to delete the account - a text',
        'contact' => 'Help and support - texts, the support address and links; only signed in or not differs (a change of account drops every copy)',
        'for_developers' => 'the API documentation page - texts; only signed in or not differs (a change of account drops every copy)',
    ];

    /** The meta a class B page carries (apps only): native_page_refresh.js refreshes a restored copy of it in place */
    public const string REFRESH_META = '<meta name="msp-page-cache" content="refresh">';

    /** Why a Records board (`records`, `ladder_{type}_{pieces}_pieces[_country]`) is class B */
    private const string FULL_TIMES_BOARD = 'a full Times board (LadderTable, fullBoard) re-rendered with its props; once "Show more" or the gap row revealed rows (a Turbo Stream, outside its Live render) the board holds them and is never re-rendered (times_board_controller.js `data-msp-refresh-hold`); the reveal GET forms drop no copy';

    /**
     * Class B: route => why it is shown from the copy and then refreshed in place - docs/features/mobile-apps/native-chrome.md
     * "Page cache, stage B" (the controllers on each page were audited for the morph; a page added here needs the same).
     */
    public const array REFRESH_ROUTES = [
        'hub' => 'Home: the catch-up feed (docs/features/home-feed/phase-2-feed.md) and the player\'s own cards; no form, the getting-started card retires itself on the server whatever the copy shows. The feed is `#home-feed`, held by the morph (data-live-ignore): chips, appended pages and scroll stay as the copy had them, fresh rows come only as "↑ N new" (home_feed_controller.js polls on msp:page-refreshed / msp:shown-again)',
        'recent_activity' => 'the activity feed - one Live Component, re-rendered at once on Back',
        'puzzle_detail' => 'solved-N-times counters, the leaderboard (PuzzleTimes, re-rendered with the filters the player left it with), the viewer\'s own times and collection badges - all a round trip old at most',
        'player_results' => 'a player\'s results: one Live Component, re-rendered with the filters left - a round trip old at most',
        'player_profile' => 'the profile\'s numbers and charts and the player\'s latest results - a round trip old at most; the "You" page and the sub-tabs stay fresh',
        'brand_puzzles' => 'a brand\'s puzzles with solved counts and the viewer\'s badges',
        'brand_puzzles_page' => 'a further page of a brand\'s puzzles',
        'brand_pieces_puzzles' => 'a brand\'s puzzles of one piece count',
        'puzzle_brands' => 'the brand directory: brand and puzzle counts grow with catalogue approvals',
        'puzzle_qa_list' => 'a puzzle\'s tips and questions (docs/features/home-feed/phase-5-puzzle-qa.md): answer counts and Helpful counts move with other players; plain server HTML - links, "Show more" frames (a loaded frame is never morphed) and Helpful forms with hidden fields only, no typed text (asking and tipping are native modals)',
        'puzzle_photos' => 'a puzzle\'s "See all" photos (docs/features/result-photos.md): a paged grid of miniatures, links and photo viewers only (built on a tap, taken down before the copy is made; a page with the viewer open is never kept) - no form, no Live Component',
        'player_photos' => 'a player\'s "See all" photos - as `puzzle_photos`',
        'players' => 'the Community page: facts and Most active of every period (all four in the page, the picked one kept through the morph by aria-selected and the panels\' hidden), People, countries and Cup - precomputed every 15 minutes - plus the viewer\'s suggestions in a frame loaded after the page (a loaded frame is never morphed)',
        'conversations_list' => 'Messages: the GET marks nothing read (opening a thread does); a tapped conversation shows as read before the visit starts (conversation_list_controller.js readOnTap - the copy and the screenshot have it read), the refresh brings the rest a round trip later; the request cards\' forms are untouched hidden fields',
        'puzzles' => 'the puzzle list (the Puzzles tab root): PuzzleSearch re-rendered from the fresh page (its grid\'s pictures keep `loaded`); with pages appended by "Show more" the copy keeps them and nothing re-renders the list (puzzle_load_more_controller.js `data-msp-refresh-hold`); the filters are its model, TomSelect taken back in the copy. The popular starting view (docs/features/puzzle-overview/popular-puzzles.md): the window is the `period` prop (a Live action, quiet), rows keyed by puzzle id, appended rows dropped before any re-render; the strips are `data-live-ignore` - a re-render keeps them as the copy had them (at most one refresh old)',
        'records' => self::FULL_TIMES_BOARD,
        'ladder_solo_500_pieces' => self::FULL_TIMES_BOARD,
        'ladder_solo_500_pieces_country' => self::FULL_TIMES_BOARD,
        'ladder_solo_1000_pieces' => self::FULL_TIMES_BOARD,
        'ladder_solo_1000_pieces_country' => self::FULL_TIMES_BOARD,
        'ladder_solo_300_pieces' => self::FULL_TIMES_BOARD,
        'ladder_solo_300_pieces_country' => self::FULL_TIMES_BOARD,
        'ladder_solo_2000_pieces' => self::FULL_TIMES_BOARD,
        'ladder_solo_2000_pieces_country' => self::FULL_TIMES_BOARD,
        'ladder_pairs_500_pieces' => self::FULL_TIMES_BOARD,
        'ladder_pairs_500_pieces_country' => self::FULL_TIMES_BOARD,
        'ladder_pairs_1000_pieces' => self::FULL_TIMES_BOARD,
        'ladder_pairs_1000_pieces_country' => self::FULL_TIMES_BOARD,
        'ladder_groups_500_pieces' => self::FULL_TIMES_BOARD,
        'ladder_groups_500_pieces_country' => self::FULL_TIMES_BOARD,
        'ladder_groups_1000_pieces' => self::FULL_TIMES_BOARD,
        'ladder_groups_1000_pieces_country' => self::FULL_TIMES_BOARD,
    ];

    /**
     * Class C pages (never kept for Back) that carry REFRESH_META all the same: when the page is shown again - a tab switch,
     * the app back in front - native_page_refresh.js refreshes it in place like a class B copy (docs/features/mobile-apps/native-chrome.md
     * "Fresh when shown again"). Route => why its morph is safe; every other page gets only its account notices then.
     */
    public const array REVISIT_ROUTES = [
        'native_you' => 'the Profile tab\'s root ("You"): the card of the player (name, picture, Member pill, three numbers), the shortcuts and lines and the e-mail banners - static links, a sign-out form with hidden fields only, no Live Component; kept fresh on Back by being C',
        'puzzle_result_detail' => 'a result opened as a page (from a notification): its reactions rows (👏 / ♡ counts and the viewer\'s own state) move with other players - a reacted state never comes back stale (docs/features/home-feed/phase-3-reactions-share.md "Fresh counts"); the page holds no typed text (the round choice is a select posted at once), no clock, nothing marked read',
    ];

    /**
     * Never class A, whatever happens to the lists above (NativeSnapshotPolicyTest) - on top of every form, sheet,
     * live and download list of NativePathConfiguration: route => why it must always be fresh. The first part is never
     * class B either (`NEVER_KEPT_ROUTES`); Home and Recent activity move too fast for A, but are B.
     */
    public const array NEVER_INSTANT_ROUTES = [
        'hub' => 'Home: the activity feed changes several times a minute - class B (refreshed in place), never A',
        'recent_activity' => 'the live activity feed - class B (refreshed in place), never A',
        'conversations_list' => 'unread conversations and pending requests - class B (the tapped one read at once, refreshed in place), never A',
        ...self::NEVER_KEPT_ROUTES,
    ];

    /**
     * Never class A nor B (NativeSnapshotPolicyTest): route => why it must always be fetched fresh.
     */
    public const array NEVER_KEPT_ROUTES = [
        // A GET that changes state: a copy shown on Back would hide that it happened
        'notifications' => 'opening it marks the notifications read; new ones must show',
        'notifications_followed_times' => 'opening it marks the times read; new ones must show',
        'notifications_dropdown' => 'opening the bell marks the notifications read',
        'conversation_detail' => 'opening the thread marks the messages read; the chat is live',
        'conversations_list_tab' => 'the Messages list\'s tab content fetched by conversation_list_controller.js - a fragment, never a page',
        'membership' => 'membership and billing state',
        'native_membership_open' => 'the in-app purchase hand-off',
        // Clocks and live competition pages
        'stopwatch' => 'a running clock',
        'stopwatch_puzzle' => 'a running clock',
        'puzzle_chess' => 'two running clocks',
        'compete_page' => 'an online competition in progress',
        'compete_advance' => 'a solve being recorded, its clock and camera',
        'online_advance_wait' => 'waits for the host\'s answer',
        'online_live' => 'a live online round',
        'online_watch' => 'a live online round',
        'online_stage_watch' => 'a live online stage',
        'online_broadcast_watch' => 'a live broadcast and its results',
        'live_results_event' => 'live result entry',
        'live_results_scan' => 'live result entry',
        'competitor_list' => 'live competition state',
        'public_standing_table' => 'live standings',
        'edition_standing' => 'live standings',
        'event_standing' => 'live standings',
        'edition_round_results' => 'round results while a competition runs',
        'league_table' => 'live league standings',
        // The apps' own plumbing
        'native_tab' => 'a redirect to the tab\'s start page (Hotwire iOS #276: a redirect target must never meet a copy)',
        'native_signed_in' => 'where the sign-in link lands in the Android app: a redirect to the Me tab\'s start page',
        'native_shortcut' => 'a redirect of a quick action',
        'native_sign_in_gate' => 'the guest gate; a signed-in player is redirected away',
        'native_sign_in_required' => 'the guest "Sign in to continue" page; a signed-in player is redirected away',
        'native_welcome' => 'the guest Home',
        'native_signed_out' => 'where signing out lands',
        'native_more' => 'the More page: the player row and the account\'s own links',
        // Galleries (docs/features/galleries.md §6.7): the owner's sharing state
        'my_galleries' => 'the owner\'s galleries and their sharing state (Shared / Paused); a copy would show a stopped link as live',
        'photo_wall' => 'the owner\'s link to their photos: Share / Stop / Reset change it, a copy would show a link that no longer works',
        'my_gallery' => 'the owner\'s album: arranging, the cover, Remove and its link change it - a copy would undo them',
        'gallery_pick' => 'selection state: a copy would show finishes picked or added before',
        'photos_select' => 'selection state: a copy would show finishes picked before',
        'gallery_sharing' => 'the people an album is shared with: Add / Remove / Add to my list change it - a copy would show somebody removed',
        'gallery_show_photos' => 'the "Show these photos to others?" prompt: answered, a copy would ask again about photos already shown',
    ];

    public function __construct(
        private PlatformDetector $platformDetector,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * The `turbo-cache-control` value of the page being rendered: `no-preview` for a class A or B page in a shell that
     * advertises `top-bar` and `nav-badges`, `no-cache` for every other page and for the web
     */
    public function turboCacheControl(): string
    {
        $route = $this->keptRoute();

        return $route !== null && (self::isInstant($route) || self::refreshes($route)) ? self::BACK_ONLY : self::FRESH;
    }

    /**
     * Whether the page being rendered is class B, or one of REVISIT_ROUTES, in such a shell: base.html.twig then adds
     * REFRESH_META (never on the web)
     */
    public function refreshesInPlace(): bool
    {
        $route = $this->keptRoute();

        return $route !== null && (self::refreshes($route) || self::refreshesWhenShownAgain($route));
    }

    /**
     * Whether the page is one of REVISIT_ROUTES (NativeSnapshotPolicyTest keeps them out of A, B and every always-fresh list)
     */
    public static function refreshesWhenShownAgain(string $route): bool
    {
        return array_key_exists($route, self::REVISIT_ROUTES);
    }

    public static function isInstant(string $route): bool
    {
        return array_key_exists($route, self::INSTANT_ROUTES) && !array_key_exists($route, self::NEVER_INSTANT_ROUTES);
    }

    public static function refreshes(string $route): bool
    {
        return array_key_exists($route, self::REFRESH_ROUTES)
            && !array_key_exists($route, self::INSTANT_ROUTES)
            && !array_key_exists($route, self::NEVER_KEPT_ROUTES);
    }

    /**
     * The route of a GET page rendered for a shell that may keep copies, else null
     */
    private function keptRoute(): null|string
    {
        foreach (self::SHELL_COMPONENTS as $component) {
            if (!$this->platformDetector->hasBridgeComponent($component)) {
                return null;
            }
        }

        $request = $this->requestStack->getCurrentRequest();

        // A page rendered as the answer to a form (a 422 re-render) is never kept
        if ($request === null || !$request->isMethod('GET')) {
            return null;
        }

        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');

        return is_string($route) ? $route : null;
    }
}
