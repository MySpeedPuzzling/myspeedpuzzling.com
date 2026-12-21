<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `live_event_shortcuts(playerId, route, routeParameters)` - the signed-in player's events of today for the "Your event is
 * live" pill (LiveEventShortcuts, docs/features/live-event-shortcut.md), without the event whose page this is.
 * base.html.twig is its only caller, and only for a signed-in player.
 */
final class LiveEventShortcutTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private LiveEventShortcuts $liveEventShortcuts,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('live_event_shortcuts', $this->liveEventShortcuts->forPlayer(...)),
        ];
    }
}
