<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `flash_floats(type, message)` - whether base.html.twig says a flash message as the floating one or as a notice above the
 * content (DESIGN.md "The Message Rule"). Something short that is done floats; trouble, long words and several lines are to
 * be read. A short message that must stay all the same is added as `stays` (money, the account) or `waiting` (somebody
 * else's turn).
 * `flash_old_look(route)` - the pages used live during a round, filmed or shown on a big screen: nothing ever floats there,
 * a message stays a box in the page. (The displays themselves have a page of their own, without any message.)
 */
final class FlashMessageTwigExtension extends AbstractExtension
{
    private const array FLOATING_TYPES = ['success', 'info'];

    /** Compete, the stage, the studio, the control room, the screens and what is watched live - a new page of this kind joins */
    private const array OLD_LOOK_ROUTES = [
        'compete_page',
        'compete_advance',
        'competition_display_control',
        'manage_round_stopwatch',
        'online_control_room',
        'online_pair_page',
        'online_stage',
        'online_broadcast',
        'online_studio',
        'online_timelapse_watch',
        // The host at the door answers one person after another: a message would lie over the next one's buttons
        'online_venue_attendance',
        'online_watch',
        'round_stopwatch',
        // "Watch the stage" and its JSON (venue-parts.md §3 "As built: S")
        'online_stage_watch',
        'online_stage_watch_state',
        'online_stage_watch_people',
        'online_stage_watch_token',
        // The Broadcast's program page for OBS (standalone, no flash box drawn - listed as every live page is)
        'online_program',
        // "Watch the broadcast" (the organiser's YouTube stream beside the live results) and its JSON
        'online_broadcast_watch',
        'online_broadcast_watch_state',
        // A commentator seat's page (B3, standalone like the program page): by link and a host's own
        'online_broadcast_seat',
        'online_broadcast_host_seat',
    ];

    /** In Latin letters - a Japanese character counts as two, it says about as much */
    private const int LONGEST_FLOATING = 120;

    public function getFunctions(): array
    {
        return [
            new TwigFunction('flash_floats', static fn (string $type, string $message): bool => in_array($type, self::FLOATING_TYPES, true)
                && mb_strwidth($message) <= self::LONGEST_FLOATING
                && str_contains(trim($message), "\n") === false),
            new TwigFunction('flash_old_look', static fn (null|string $route): bool => in_array($route, self::OLD_LOOK_ROUTES, true)),
        ];
    }
}
