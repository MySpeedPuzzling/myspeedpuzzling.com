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
 * - class B (stage B, not built): instant, then refreshed in place - docs/TODO.md "Apps: page cache stage B";
 * - class C, everything else: `no-cache`, fetched fresh as before. Forgetting a page here makes it fresh, never stale.
 *
 * The web always sends `no-cache` (its Back is a full page load, assets/app.js), and so does any shell that does not
 * advertise both `top-bar` and `nav-badges`: those builds draw unread counts from the page itself (the slim web header,
 * unread icons in `button`), which a restored copy would show stale. NativeSnapshotPolicyTest keeps the C lists out of A.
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

    /**
     * Never class A, whatever happens to the lists above (NativeSnapshotPolicyTest) - on top of every form, sheet,
     * live and download list of NativePathConfiguration: route => why it must always be fresh.
     */
    public const array NEVER_INSTANT_ROUTES = [
        // A GET that changes state: a copy shown on Back would hide that it happened
        'notifications' => 'opening it marks the notifications read; new ones must show',
        'notifications_dropdown' => 'opening the bell marks the notifications read',
        'conversation_detail' => 'opening the thread marks the messages read; the chat is live',
        'conversations_list' => 'unread conversations and pending requests - stage B with the optimistic read on tap',
        'conversations_list_tab' => 'unread conversations and pending requests',
        'hub' => 'Home: the activity feed changes several times a minute; retires the getting-started card on view',
        'recent_activity' => 'the live activity feed',
        'membership' => 'membership and billing state',
        'native_membership_open' => 'the in-app purchase hand-off',
        // Clocks and live competition pages
        'stopwatch' => 'a running clock',
        'stopwatch_puzzle' => 'a running clock',
        'compete_page' => 'an online competition in progress',
        'online_live' => 'a live online round',
        'online_watch' => 'a live online round',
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
        'native_shortcut' => 'a redirect of a quick action',
        'native_sign_in_gate' => 'the guest gate; a signed-in player is redirected away',
        'native_welcome' => 'the guest Home',
        'native_signed_out' => 'where signing out lands',
        'native_more' => 'the More page: the player row and the account\'s own links',
    ];

    public function __construct(
        private PlatformDetector $platformDetector,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * The `turbo-cache-control` value of the page being rendered: `no-preview` for a class A page in a shell that
     * advertises `top-bar` and `nav-badges`, `no-cache` for every other page and for the web
     */
    public function turboCacheControl(): string
    {
        foreach (self::SHELL_COMPONENTS as $component) {
            if (!$this->platformDetector->hasBridgeComponent($component)) {
                return self::FRESH;
            }
        }

        $request = $this->requestStack->getCurrentRequest();

        // A page rendered as the answer to a form (a 422 re-render) is never kept
        if ($request === null || !$request->isMethod('GET')) {
            return self::FRESH;
        }

        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');

        return is_string($route) && self::isInstant($route) ? self::BACK_ONLY : self::FRESH;
    }

    public static function isInstant(string $route): bool
    {
        return array_key_exists($route, self::INSTANT_ROUTES) && !array_key_exists($route, self::NEVER_INSTANT_ROUTES);
    }
}
